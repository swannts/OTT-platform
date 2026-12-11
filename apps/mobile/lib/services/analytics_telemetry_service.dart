import 'dart:async';
import 'dart:math';

import 'package:nb_utils/nb_utils.dart';
import 'package:swann_ott/network/network_utils.dart';
import 'package:swann_ott/utils/api_end_points.dart';

class AnalyticsTelemetryService {
  AnalyticsTelemetryService._();

  static final AnalyticsTelemetryService instance = AnalyticsTelemetryService._();

  static const int _maxBatchSize = 25;
  static const int _maxBufferSize = 200;
  static const String _viewerKeyStorage = 'noor_analytics_viewer_key';
  static const String _viewerExpStorage = 'noor_analytics_viewer_exp';

  final List<Map<String, dynamic>> _queue = <Map<String, dynamic>>[];
  final Set<String> _seenEventIds = <String>{};
  final Map<String, int> _sessionSequences = <String, int>{};
  Timer? _flushTimer;
  bool _flushing = false;
  int _consecutiveFailures = 0;

  String? _storedSignedViewerKey() {
    final existing = getStringAsync(_viewerKeyStorage);
    if (existing.startsWith('anon_v2.') || existing.startsWith('anon_v1.')) {
      return existing;
    }
    return null;
  }

  bool _needsIdentityRenewal() {
    final existing = _storedSignedViewerKey();
    if (existing == null || !existing.startsWith('anon_v2.')) return true;
    final expIso = getStringAsync(_viewerExpStorage);
    final exp = DateTime.tryParse(expIso);
    if (exp == null) return true;
    return exp.difference(DateTime.now().toUtc()).inDays < 7;
  }

  Future<String?> ensureAnonymousIdentity() async {
    final existing = _storedSignedViewerKey();
    if (existing != null && existing.startsWith('anon_v2.') && !_needsIdentityRenewal()) {
      return existing;
    }
    try {
      final res = await handleResponse(
        await buildHttpResponse(
          APIEndPoints.analyticsAnonymousIdentity,
          method: HttpMethodType.POST,
          request: existing != null ? <String, dynamic>{'current_viewer_key': existing} : <String, dynamic>{},
        ),
      );
      final data = res is Map ? (res['data'] is Map ? res['data'] as Map : res) : null;
      final token = data?['viewer_key']?.toString();
      final exp = data?['expires_at']?.toString();
      if (token != null && token.startsWith('anon_v2.')) {
        await setValue(_viewerKeyStorage, token);
        if (exp != null) {
          await setValue(_viewerExpStorage, exp);
        }
        return token;
      }
    } catch (_) {
      // keep existing valid token if offline
    }
    return existing;
  }

  String _uuidV4() {
    final rng = Random.secure();
    final bytes = List<int>.generate(16, (_) => rng.nextInt(256));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    String hex(int b) => b.toRadixString(16).padLeft(2, '0');
    final h = bytes.map(hex).join();
    return '${h.substring(0, 8)}-${h.substring(8, 12)}-${h.substring(12, 16)}-${h.substring(16, 20)}-${h.substring(20, 32)}';
  }

  void ensureStarted() {
    _flushTimer ??= Timer.periodic(const Duration(seconds: 15), (_) {
      flush();
    });
  }

  void track({
    required String category,
    required String type,
    String appId = 'mobile',
    String? playbackSessionId,
    String? contentType,
    String? contentId,
    int? profileId,
    String? mediaVersion,
    int? positionSeconds,
    int? watchedSeconds,
    int? bufferMs,
    int? bitrateKbps,
    String? resolution,
    String? searchQuery,
    int? searchResultsCount,
    double? playbackSpeed,
    String? deviceClass,
    Map<String, dynamic>? metadata,
  }) {
    ensureStarted();
    final eventId = _uuidV4();
    if (_seenEventIds.contains(eventId)) return;
    _seenEventIds.add(eventId);
    if (_seenEventIds.length > 500) {
      _seenEventIds.remove(_seenEventIds.first);
    }

    if (_queue.length >= _maxBufferSize) {
      _queue.removeAt(0);
    }

    int? seq;
    if (playbackSessionId != null) {
      seq = (_sessionSequences[playbackSessionId] ?? 0) + 1;
      _sessionSequences[playbackSessionId] = seq;
    }

    final mergedMeta = <String, dynamic>{
      if (metadata != null) ...metadata,
      if (playbackSpeed != null) 'playback_speed': playbackSpeed,
    };

    _queue.add(<String, dynamic>{
      'event_id': eventId,
      'schema_version': '1.0',
      'event_category': category,
      'event_type': type,
      'occurred_at': DateTime.now().toUtc().toIso8601String(),
      'app_id': appId,
      'viewer_key': _storedSignedViewerKey() ?? 'pending-server-identity',
      if (deviceClass != null) 'device_class': deviceClass,
      if (playbackSessionId != null) 'playback_session_id': playbackSessionId,
      if (seq != null) 'sequence_number': seq,
      if (contentType != null) 'content_type': contentType,
      if (contentId != null) 'content_id': contentId,
      if (profileId != null) 'profile_id': profileId,
      if (mediaVersion != null) 'media_version': mediaVersion,
      if (positionSeconds != null) 'position_seconds': positionSeconds,
      if (watchedSeconds != null) 'watched_seconds': watchedSeconds,
      if (bufferMs != null) 'buffer_ms': bufferMs,
      if (bitrateKbps != null) 'bitrate_kbps': bitrateKbps,
      if (resolution != null) 'resolution': resolution,
      if (searchQuery != null) 'search_query': searchQuery,
      if (searchResultsCount != null) 'search_results_count': searchResultsCount,
      if (mergedMeta.isNotEmpty) 'metadata': mergedMeta,
    });

    if (_queue.length >= _maxBatchSize) {
      flush();
    }
  }

  Future<void> flush() async {
    if (_flushing || _queue.isEmpty) return;
    _flushing = true;
    try {
      final serverKey = await ensureAnonymousIdentity();
      if (serverKey == null || serverKey.isEmpty) {
        return;
      }
      final rawBatch = _queue.take(_maxBatchSize).toList(growable: false);
      _queue.removeRange(0, rawBatch.length);
      final batch = rawBatch.map((e) {
        final copy = Map<String, dynamic>.from(e);
        final current = copy['viewer_key']?.toString() ?? '';
        if (!current.startsWith('anon_v2.')) {
          copy['viewer_key'] = serverKey;
        }
        return copy;
      }).toList(growable: false);

      try {
        await handleResponse(
          await buildHttpResponse(
            APIEndPoints.analyticsEventsBatch,
            method: HttpMethodType.POST,
            request: <String, dynamic>{'events': batch},
          ),
        );
        _consecutiveFailures = 0;
      } catch (_) {
        _consecutiveFailures++;
        if (_consecutiveFailures <= 3 && _queue.length + batch.length <= _maxBufferSize) {
          _queue.insertAll(0, batch);
        }
      }
    } finally {
      _flushing = false;
    }
  }

  void dispose() {
    _flushTimer?.cancel();
    _flushTimer = null;
  }
}
