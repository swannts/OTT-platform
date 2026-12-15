import 'package:flutter_test/flutter_test.dart';
import 'package:swann_ott/screens/content/model/playback_authorization.dart';

void main() {
  final payload = {
    'playback_session': {'session_id': 's1', 'media_version': 'asset:42'},
    'video_qualities': [
      {'quality': 'Auto', 'url_type': 'HLS', 'url': 'https://media.example/master.m3u8'},
    ],
    'subtitles': [
      {'language': 'bn', 'subtitle_file': 'bn.vtt', 'is_default': 1},
      {'language': 'en', 'subtitle_file': null},
    ],
    'drm': {
      'enabled': true,
      'provider': 'widevine',
      'entitlement_token': 'fixture',
      'drm_systems': {'widevine': true},
    },
  };

  test('reads Rust session, quality, subtitle and DRM fields', () {
    final auth = PlaybackAuthorization.fromJson(payload);
    expect(auth.sessionId, 's1');
    expect(auth.mediaVersion, 'asset:42');
    expect(auth.videoQualities.single['url_type'], 'HLS');
    expect(auth.subtitles.single['language'], 'bn');
    expect(auth.drm?.drmSystems['widevine'], isTrue);
    expect(auth.drm?.entitlementToken, 'fixture');
  });

  test('rejects missing sessions and empty playback URLs', () {
    for (final invalid in [
      {...payload, 'playback_session': null},
      {...payload, 'video_qualities': [{'url': ''}]},
    ]) {
      expect(() => PlaybackAuthorization.fromJson(invalid), throwsFormatException);
    }
  });
}
