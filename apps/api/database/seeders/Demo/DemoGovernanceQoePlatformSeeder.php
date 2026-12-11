<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class DemoGovernanceQoePlatformSeeder
{
    public function run(DemoContext $ctx): void
    {
        $now = $ctx->asOfUtc->toDateTimeString();
        $admin = $ctx->entities['admin'];
        $adminId = $admin->getKey();
        $securityLead = $ctx->entities['staff']['security_lead'] ?? $admin;
        $opsLead = $ctx->entities['staff']['ops_lead'] ?? $admin;
        $customers = array_values($ctx->entities['customers'] ?? []);
        $ownedSessionIds = $ctx->ownedIds('playback_sessions');
        $sessions = $ownedSessionIds !== []
            ? DB::table('playback_sessions')
                ->whereIn('session_id', array_slice($ownedSessionIds, 0, 20))
                ->get(['session_id', 'user_id', 'content_type', 'content_id'])
            : collect();
        $mediaAssets = array_slice($ctx->entities['media_assets'] ?? $ctx->ownedIds('media_assets'), 0, 6);
        $deviceMap = $ctx->entities['devices'] ?? [];

        // 1. playback_diagnostic_events (int AI PK)
        if (Schema::hasTable('playback_diagnostic_events') && $sessions->isNotEmpty()) {
            $codes = ['BUFFER_STALL', 'BITRATE_DROP', 'CDN_TIMEOUT', 'DRM_LICENSE_RETRY', 'STARTUP_DELAY'];
            $qualities = ['1080p', '720p', '480p', '360p'];
            for ($i = 0; $i < 40; $i++) {
                $sess = $sessions[$i % $sessions->count()];
                $occurred = $ctx->asOfUtc->copy()->subHours($i * 3)->toDateTimeString();
                $code = $codes[$i % count($codes)];
                $existingPde = DB::table('playback_diagnostic_events')
                    ->where('session_id', $sess->session_id)
                    ->where('event_code', $code)
                    ->where('occurred_at', $occurred)
                    ->value('id');
                if (! $existingPde) {
                    $pdeId = DB::table('playback_diagnostic_events')->insertGetId([
                        'user_id' => $sess->user_id,
                        'device_id' => $deviceMap[$sess->user_id] ?? null,
                        'session_id' => $sess->session_id,
                        'event_code' => $code,
                        'content_type' => $sess->content_type,
                        'content_id' => $sess->content_id,
                        'occurred_at' => $occurred,
                        'duration_ms' => 450 + ($i * 65),
                        'quality' => $qualities[$i % count($qualities)],
                        'created_at' => $occurred,
                        'updated_at' => $occurred,
                    ]);
                    $ctx->track('playback_diagnostic_events', (string) $pdeId);
                }
            }
        }

        // 2. operations_alert_thresholds (UUID PK)
        if (Schema::hasTable('operations_alert_thresholds')) {
            $thresholds = [
                ['playback_error_rate_pct', 2.5, 5.0],
                ['rebuffer_ratio_pct', 3.0, 6.0],
                ['payment_failure_rate_pct', 4.0, 8.0],
                ['transcode_queue_depth', 25, 60],
                ['stale_analytics_minutes', 30, 90],
            ];
            foreach ($thresholds as [$mKey, $warn, $crit]) {
                $id = $ctx->deterministicUuid("ops-thresh:{$mKey}");
                DB::table('operations_alert_thresholds')->updateOrInsert(['metric_key' => $mKey], [
                    'id' => $id,
                    'warning_threshold' => $warn,
                    'critical_threshold' => $crit,
                    'is_active' => 1,
                    'updated_by' => $opsLead->getKey(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $ctx->track('operations_alert_thresholds', $id);
            }
        }

        // 3. operations_events (int AI PK)
        if (Schema::hasTable('operations_events')) {
            $opsEvents = [
                ['HLS_SEGMENT_CACHE_WARM', 'cdn', 'info', 'Pre-warmed Dhaka POP edge cache for Friday premiere'],
                ['WORKER_QUEUE_LAG', 'media-worker', 'warning', 'Go worker transcode queue briefly exceeded 15 jobs'],
                ['LIVETV_PROBE_RECOVERED', 'live-tv', 'info', 'Channel #1 stream probe recovered within 12s'],
                ['ANALYTICS_ROLLUP_OK', 'analytics', 'info', 'Hourly Dhaka rollup completed without stale claims'],
            ];
            foreach ($opsEvents as $oIdx => [$code, $svc, $sev, $summary]) {
                $winStart = $ctx->asOfUtc->copy()->subHours(($oIdx + 1) * 4)->toDateTimeString();
                $existingOe = DB::table('operations_events')
                    ->where('event_code', $code)
                    ->where('window_started_at', $winStart)
                    ->value('id');
                if (! $existingOe) {
                    $oeId = DB::table('operations_events')->insertGetId([
                        'event_code' => $code,
                        'service' => $svc,
                        'severity' => $sev,
                        'summary' => $summary,
                        'window_started_at' => $winStart,
                        'occurrence_count' => $oIdx + 1,
                        'created_at' => $winStart,
                    ]);
                    $ctx->track('operations_events', (string) $oeId);
                }
            }
        }

        // 4. admin_security_cases & admin_security_case_events (UUID PK)
        if (Schema::hasTable('admin_security_cases')) {
            foreach (['account_sharing', 'payment_velocity', 'credential_stuffing'] as $sIdx => $cType) {
                $caseId = $ctx->deterministicUuid("sec-case:{$cType}");
                $custId = isset($customers[$sIdx]) ? $customers[$sIdx]['user']->getKey() : $adminId;
                $status = $sIdx === 2 ? 'resolved' : 'investigating';
                DB::table('admin_security_cases')->updateOrInsert(['id' => $caseId], [
                    'case_type' => $cType,
                    'severity' => $sIdx === 1 ? 'high' : 'medium',
                    'status' => $status,
                    'subject_user_id' => $custId,
                    'assigned_to' => $securityLead->getKey(),
                    'summary' => "Synthetic {$cType} security review #{$sIdx}",
                    'resolution_note' => $status === 'resolved' ? 'Cleared after token rotation.' : null,
                    'opened_by' => $adminId,
                    'resolved_by' => $status === 'resolved' ? $securityLead->getKey() : null,
                    'resolved_at' => $status === 'resolved' ? $now : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $ctx->track('admin_security_cases', $caseId);

                if (Schema::hasTable('admin_security_case_events')) {
                    $evId = $ctx->deterministicUuid("sec-case-ev:{$caseId}");
                    DB::table('admin_security_case_events')->updateOrInsert(['id' => $evId], [
                        'case_id' => $caseId,
                        'event_type' => 'status_changed',
                        'from_status' => 'open',
                        'to_status' => $status,
                        'note' => 'Assigned for security team review (demo).',
                        'actor_id' => $securityLead->getKey(),
                        'created_at' => $now,
                    ]);
                    $ctx->track('admin_security_case_events', $evId);
                }
            }
        }

        // 5. admin_privacy_requests & admin_privacy_request_events (UUID PK)
        if (Schema::hasTable('admin_privacy_requests') && $customers !== []) {
            foreach (array_slice($customers, 0, 3) as $pIdx => $cust) {
                $uid = $cust['user']->getKey();
                $reqType = $pIdx === 2 ? 'account_deletion' : 'data_export';
                $reqStatus = $pIdx === 0 ? 'completed' : 'in_review';
                $prId = $ctx->deterministicUuid("privacy-req:{$uid}:{$pIdx}");
                DB::table('admin_privacy_requests')->updateOrInsert(['id' => $prId], [
                    'user_id' => $uid,
                    'request_type' => $reqType,
                    'status' => $reqStatus,
                    'customer_note' => 'Demo privacy governance request #' . ($pIdx + 1),
                    'identity_verified_at' => $now,
                    'review_owner_id' => $securityLead->getKey(),
                    'review_started_at' => $now,
                    'decision_by' => $reqStatus === 'completed' ? $adminId : null,
                    'decision_at' => $reqStatus === 'completed' ? $now : null,
                    'review_note' => $reqStatus === 'completed' ? 'Export archive prepared cleanly.' : 'Pending DPO verification.',
                    'resolved_by' => $reqStatus === 'completed' ? $adminId : null,
                    'resolved_at' => $reqStatus === 'completed' ? $now : null,
                    'active_key' => $reqStatus === 'in_review' ? "demo-active:{$uid}:{$reqType}" : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $ctx->track('admin_privacy_requests', $prId);

                if (Schema::hasTable('admin_privacy_request_events')) {
                    $peId = $ctx->deterministicUuid("privacy-ev:{$prId}");
                    DB::table('admin_privacy_request_events')->updateOrInsert(['id' => $peId], [
                        'request_id' => $prId,
                        'actor_id' => $securityLead->getKey(),
                        'actor_kind' => 'staff',
                        'action' => 'review_started',
                        'from_status' => 'submitted',
                        'to_status' => $reqStatus,
                        'note' => 'Verified customer identity before processing.',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $ctx->track('admin_privacy_request_events', $peId);
                }
            }
        }

        // 6. admin_automation_rules, versions, executions (UUID PK)
        if (Schema::hasTable('admin_automation_rules')) {
            $rules = [
                ['Escalate High-Priority SLA Breach', 'sla_breach', 'create_task', 'first_response'],
                ['Auto-Flag Repeated Payment Failures', 'payment_anomaly', 'open_incident', 'gateway_error'],
            ];
            foreach ($rules as $rIdx => [$name, $trig, $act, $breach]) {
                $rId = $ctx->deterministicUuid("auto-rule:{$rIdx}");
                DB::table('admin_automation_rules')->updateOrInsert(['id' => $rId], [
                    'name' => $name,
                    'trigger_type' => $trig,
                    'action_type' => $act,
                    'breach_kind' => $breach,
                    'status' => 'active',
                    'version' => 1,
                    'created_by' => $adminId,
                    'updated_by' => $adminId,
                    'change_reason' => 'Initial operational automation baseline (demo)',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $ctx->track('admin_automation_rules', $rId);

                if (Schema::hasTable('admin_automation_rule_versions')) {
                    $rvId = $ctx->deterministicUuid("auto-rule-ver:{$rId}:1");
                    DB::table('admin_automation_rule_versions')->updateOrInsert(['id' => $rvId], [
                        'rule_id' => $rId,
                        'version' => 1,
                        'name' => $name,
                        'trigger_type' => $trig,
                        'action_type' => $act,
                        'breach_kind' => $breach,
                        'status' => 'active',
                        'changed_by' => $adminId,
                        'change_reason' => 'Initial operational automation baseline (demo)',
                        'created_at' => $now,
                    ]);
                    $ctx->track('admin_automation_rule_versions', $rvId);
                }

                if (Schema::hasTable('admin_automation_executions')) {
                    $aeId = $ctx->deterministicUuid("auto-exec:{$rId}:1");
                    $ownedTickets = $ctx->entities['tickets'] ?? $ctx->ownedIds('support_tickets');
                    $sourceTicketId = $ownedTickets !== []
                        ? (string) $ownedTickets[$rIdx % count($ownedTickets)]
                        : (string) $rId;
                    DB::table('admin_automation_executions')->insertOrIgnore([
                        'id' => $aeId,
                        'rule_id' => $rId,
                        'rule_version' => 1,
                        'idempotency_key' => "demo-auto-exec-{$rIdx}",
                        'source_type' => 'support_ticket',
                        'source_id' => $sourceTicketId,
                        'event_type' => $trig,
                        'status' => 'succeeded',
                        'context' => json_encode(['demo' => true, 'rule' => $name], JSON_THROW_ON_ERROR),
                        'attempt_count' => 1,
                        'completed_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $ctx->track('admin_automation_executions', $aeId);
                }
            }
        }

        // 7. platform_feature_flags & platform_translation_overrides (UUID PK)
        if (Schema::hasTable('platform_feature_flags')) {
            $flags = [
                ['bangla_default_locale', 'Default storefront locale to Bangla (bn) for Bangladesh visitors', 1],
                ['ppv_rentals_enabled', 'Enable individual Pay-Per-View movie rentals via SSLCOMMERZ', 1],
                ['live_tv_epg_enabled', 'Display program guide schedules on Live TV channels', 1],
                ['adaptive_bitrate_streaming', 'Prefer multi-bitrate HLS ABR manifests for playback', 1],
            ];
            foreach ($flags as [$key, $desc, $enabled]) {
                $id = $ctx->deterministicUuid("flag:{$key}");
                DB::table('platform_feature_flags')->updateOrInsert(['flag_key' => $key], [
                    'id' => $id,
                    'description' => $desc,
                    'is_enabled' => $enabled,
                    'updated_by' => $adminId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $ctx->track('platform_feature_flags', $id);
            }
        }

        if (Schema::hasTable('platform_translation_overrides')) {
            $overrides = [
                ['bn', 'cta.upgrade_vip', 'ভিআইপি মেম্বারশিপ নিন'],
                ['en', 'cta.upgrade_vip', 'Upgrade to VIP Membership'],
                ['bn', 'nav.live_tv', 'লাইভ টিভি'],
                ['en', 'nav.live_tv', 'Live TV'],
            ];
            foreach ($overrides as [$loc, $tKey, $tVal]) {
                $id = $ctx->deterministicUuid("tr-ovr:{$loc}:{$tKey}");
                DB::table('platform_translation_overrides')->updateOrInsert(['locale' => $loc, 'translation_key' => $tKey], [
                    'id' => $id,
                    'translation_value' => $tVal,
                    'updated_by' => $adminId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $ctx->track('platform_translation_overrides', $id);
            }
        }

        // 8. media_quality_reviews & admin_media_saved_searches
        if (Schema::hasTable('media_quality_reviews')) {
            foreach ($mediaAssets as $mIdx => $mId) {
                $existingMqr = DB::table('media_quality_reviews')->where('media_asset_id', $mId)->value('id');
                if (! $existingMqr) {
                    $mqrId = DB::table('media_quality_reviews')->insertGetId([
                        'media_asset_id' => $mId,
                        'reviewed_by' => $opsLead->getKey(),
                        'decision' => 'approved',
                        'notes' => 'Audio LUFS and 1080p GOP alignment verified (demo #' . ($mIdx + 1) . ').',
                        'technical_snapshot' => json_encode(['vmaf' => 94.2, 'loudness_lufs' => -14.1], JSON_THROW_ON_ERROR),
                        'created_at' => $now,
                    ]);
                    $ctx->track('media_quality_reviews', (string) $mqrId);
                }
            }
        }

        if (Schema::hasTable('admin_media_saved_searches')) {
            foreach ([['Ready HD Masters', ['status' => 'ready']], ['Pending QC Review', ['status' => 'review_pending']]] as $sIdx => [$sName, $filters]) {
                $ssId = $ctx->deterministicUuid("media-search:{$sIdx}");
                DB::table('admin_media_saved_searches')->updateOrInsert(['id' => $ssId], [
                    'user_id' => $adminId,
                    'name' => $sName,
                    'filters' => json_encode($filters, JSON_THROW_ON_ERROR),
                    'is_shared' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $ctx->track('admin_media_saved_searches', $ssId);
            }
        }

        // 9. analytics_report_runs (int AI PK)
        if (Schema::hasTable('analytics_report_runs')) {
            foreach (['revenue', 'content', 'subscriptions', 'audience'] as $grp) {
                $rrId = DB::table('analytics_report_runs')->where('metric_group', $grp)->where('requested_by', $adminId)->value('id')
                    ?: DB::table('analytics_report_runs')->insertGetId([
                        'requested_by' => $adminId,
                        'metric_group' => $grp,
                        'date_from' => $ctx->asOfDhaka->copy()->subDays(29)->toDateString(),
                        'date_to' => $ctx->asOfDhaka->toDateString(),
                        'scheduled_at' => $now,
                        'status' => 'completed',
                        'generated_at' => $now,
                        'attempts' => 1,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                $ctx->track('analytics_report_runs', (string) $rrId);
            }
        }

        // 10. web_homepage_config_revisions (int AI PK)
        if (Schema::hasTable('web_homepage_config_revisions')) {
            $pubId = $ctx->deterministicUuid('homepage-rev:published');
            $existing = DB::table('web_homepage_config_revisions')->where('public_id', $pubId)->value('id');
            $hrId = $existing ?: DB::table('web_homepage_config_revisions')->insertGetId([
                'public_id' => $pubId,
                'config' => json_encode([
                    'sections' => [
                        ['key' => 'latest-movies', 'title' => 'Trending Now', 'title_bn' => 'এখন ট্রেন্ডিং', 'enabled' => true],
                        ['key' => 'live-now', 'title' => 'Live Now', 'title_bn' => 'এখন লাইভ', 'enabled' => true],
                        ['key' => 'popular-tvshows', 'title' => 'Popular TV Shows', 'title_bn' => 'জনপ্রিয় টিভি সিরিজ', 'enabled' => true],
                    ],
                ], JSON_THROW_ON_ERROR),
                'created_by' => $adminId,
                'change_type' => 'published',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $ctx->track('web_homepage_config_revisions', (string) $hrId);
        }
    }
}
