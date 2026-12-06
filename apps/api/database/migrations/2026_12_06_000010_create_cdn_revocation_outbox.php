<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cdn_session_revocations', function (Blueprint $table): void {
            $table->id();
            $table->string('session_id', 128)->unique();
            $table->timestamp('session_expires_at');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable()->index();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
        });

        // A database trigger captures every path that closes a playback session,
        // including raw query-builder updates and future entitlement revocations.
        if (DB::getDriverName() === 'mysql') {
            DB::unprepared("CREATE TRIGGER playback_session_cdn_revoke AFTER UPDATE ON playback_sessions FOR EACH ROW
                BEGIN
                    IF OLD.ended_at IS NULL AND NEW.ended_at IS NOT NULL THEN
                        INSERT INTO cdn_session_revocations (session_id, session_expires_at, attempts, next_attempt_at, created_at, updated_at)
                        VALUES (NEW.session_id, NEW.expires_at, 0, NOW(), NOW(), NOW())
                        ON DUPLICATE KEY UPDATE session_expires_at = GREATEST(session_expires_at, VALUES(session_expires_at)),
                            next_attempt_at = NOW(), updated_at = NOW();
                    END IF;
                END");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS playback_session_cdn_revoke');
        }
        Schema::dropIfExists('cdn_session_revocations');
    }
};
