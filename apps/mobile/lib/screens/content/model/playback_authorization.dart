class DrmConfig {
  final bool enabled;
  final String? provider;
  final String? licenseUrl;
  final String? certificateUrl;
  final String? entitlementToken;
  final String? expiresAt;
  final Map<String, bool> drmSystems;

  const DrmConfig({
    required this.enabled,
    this.provider,
    this.licenseUrl,
    this.certificateUrl,
    this.entitlementToken,
    this.expiresAt,
    this.drmSystems = const {},
  });

  factory DrmConfig.fromJson(Map<String, dynamic> json) {
    final rawSystems = json['drm_systems'] is Map
        ? Map<String, dynamic>.from(json['drm_systems'] as Map)
        : const <String, dynamic>{};
    final parsedSystems = <String, bool>{};
    for (final entry in rawSystems.entries) {
      if (entry.value is bool) {
        parsedSystems[entry.key] = entry.value as bool;
      }
    }

    return DrmConfig(
      enabled: json['enabled'] == true,
      provider: json['provider'] is String ? json['provider'] as String : null,
      licenseUrl:
          json['license_url'] is String ? json['license_url'] as String : null,
      certificateUrl: json['certificate_url'] is String
          ? json['certificate_url'] as String
          : null,
      entitlementToken: json['entitlement_token'] is String
          ? json['entitlement_token'] as String
          : null,
      expiresAt:
          json['expires_at'] is String ? json['expires_at'] as String : null,
      drmSystems: parsedSystems,
    );
  }
}

/// Mobile contract returned by the protected playback authorization endpoint.
///
/// This DTO stays independent of the content presentation models so its
/// validation can be tested without bootstrapping the full Flutter app.
class PlaybackAuthorization {
  final String sessionId;
  final String expiresAt;
  final String mediaVersion;
  final String? mediaUrl;
  final List<Map<String, dynamic>> videoQualities;
  final List<Map<String, dynamic>> subtitles;
  final DrmConfig? drm;

  const PlaybackAuthorization({
    required this.sessionId,
    required this.expiresAt,
    this.mediaVersion = 'v1',
    required this.videoQualities,
    this.mediaUrl,
    this.subtitles = const [],
    this.drm,
  });

  factory PlaybackAuthorization.fromJson(Map<String, dynamic> json) {
    final session = json['playback_session'] is Map
        ? Map<String, dynamic>.from(json['playback_session'] as Map)
        : <String, dynamic>{};
    final qualities = json['video_qualities'] is List
        ? (json['video_qualities'] as List)
            .whereType<Map>()
            .map((quality) => Map<String, dynamic>.from(quality))
            .where((quality) =>
                quality['url'] is String &&
                (quality['url'] as String).isNotEmpty)
            .toList(growable: false)
        : <Map<String, dynamic>>[];
    final sessionId = session['session_id'];
    if (sessionId is! String || sessionId.isEmpty || qualities.isEmpty) {
      throw const FormatException(
          'Playback authorization response is incomplete.');
    }
    final tracks = json['subtitles'] ?? json['subtitle_info'] ?? json['tracks'];
    final rawDrm = json['drm'] is Map
        ? Map<String, dynamic>.from(json['drm'] as Map)
        : null;
    final rawVersion = json['media_version'] ?? session['media_version'];
    final resolvedVersion = rawVersion is String && rawVersion.isNotEmpty ? rawVersion : 'v1';
    return PlaybackAuthorization(
      sessionId: sessionId,
      expiresAt: session['expires_at'] is String
          ? session['expires_at'] as String
          : '',
      mediaVersion: resolvedVersion,
      mediaUrl: session['media_url'] is String
          ? session['media_url'] as String
          : null,
      videoQualities: qualities,
      subtitles: tracks is List
          ? tracks.whereType<Map>().map((track) => Map<String, dynamic>.from(track))
              .where((track) {
                final source = track['src'] ?? track['subtitle_file'] ?? track['url'];
                return source is String && source.trim().isNotEmpty;
              }).toList(growable: false)
          : const [],
      drm: rawDrm != null ? DrmConfig.fromJson(rawDrm) : null,
    );
  }
}
