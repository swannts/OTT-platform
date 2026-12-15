import 'dart:async';
import 'dart:io';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:get/get.dart';
import 'package:nb_utils/nb_utils.dart';
import 'package:swann_ott/ads/managers/ad_manager.dart';
import 'package:swann_ott/network/core_api.dart';
import 'package:swann_ott/screens/content/model/content_model.dart';
import 'package:swann_ott/screens/content/model/playback_authorization.dart';
import 'package:swann_ott/services/analytics_telemetry_service.dart';
import 'package:swann_ott/utils/api_end_points.dart';
import 'package:swann_ott/utils/colors.dart';
import 'package:swann_ott/utils/common_base.dart';
import 'package:swann_ott/utils/common_functions.dart';
import 'package:swann_ott/utils/constants.dart';
import 'package:swann_ott/video_players/component/common/thumbnail_component.dart';
import 'package:swann_ott/video_players/helper/player_manager.dart';
import 'package:wakelock_plus/wakelock_plus.dart';

import '../../main.dart';

enum VideoPlayerStage { loading, playing, error, adPlaying }

class VideoPlayersController extends GetxController with WidgetsBindingObserver {
  //region Variables
  // --- Core Dependencies ---
  final PlayerManager playerManager = PlayerManager();
  late final AdManager adManager;
  final ThumbnailController thumbnailController = ThumbnailController();

  // --- State Variables ---
  Rx<VideoPlayerStage> stage = VideoPlayerStage.loading.obs;
  RxBool isInitialized = false.obs;
  RxBool hasError = false.obs;
  RxString errorMessage = ''.obs;
  RxBool isBuffering = false.obs;

  // --- Video Data ---
  late ContentModel videoModel;
  Rx<VideoData> currentQuality = VideoData().obs;
  RxString currentVideoUrl = ''.obs;
  RxString currentVideoType = ''.obs;
  Rx<SubtitleModel> currentSubtitle = SubtitleModel().obs;
  RxList<PosterDataModel> remainingEpisodes = <PosterDataModel>[].obs;

  final Function(ContentModel newEpisodeData)? onEpisodeChanged;

  // --- UI Controls ---
  RxBool showSkipIntro = false.obs;
  RxBool showNextEpisode = false.obs;

  // --- Internal State ---
  Duration? introStart;
  Duration? introEnd;
  Duration _lastSavedPosition = Duration.zero;
  RxString subtitleText = ''.obs;
  bool isFromDownloads = false;
  String? _playbackSessionId;
  String? _mediaVersion;
  DrmConfig? _drmConfig;
  DrmConfig? get drmConfig => _drmConfig;
  Timer? _playbackHeartbeat;
  bool _isRefreshingPlayback = false;
  DateTime? _rebufferStartTime;
  Worker? _bufferingWorker;
  Worker? _watchWorker;
  final _watchClock = Stopwatch();
  int _reportedSeconds = 0;

  void _syncWatchClock() {
    if (_playbackSessionId != null && playerManager.isPlaying.value && !playerManager.isBuffering.value) {
      _watchClock.start();
    } else {
      _watchClock.stop();
    }
  }

  //endregion

  VideoPlayersController({
    List<PosterDataModel>? remainingEpisodes,
    this.isFromDownloads = false,
    this.onEpisodeChanged,
  }) {
    if (remainingEpisodes != null) {
      this.remainingEpisodes.assignAll(remainingEpisodes);
    }
  }

  //region Initialization
  @override
  void onInit() {
    SystemChrome.setEnabledSystemUIMode(SystemUiMode.immersiveSticky);
    SystemChrome.setPreferredOrientations([
      DeviceOrientation.landscapeLeft,
      DeviceOrientation.landscapeRight,
    ]);
    super.onInit();
    WidgetsBinding.instance.addObserver(this);
    adManager = AdManager(playerManager);

    // Assign callbacks
    playerManager.onProgress = _onProgress;
    playerManager.onEvent = _onPlayerEvent;
    _bufferingWorker = ever<bool>(playerManager.isBuffering, (buffering) {
      _syncWatchClock();
      _handleBufferingChanged(buffering);
    });
    _watchWorker = ever<bool>(playerManager.isPlaying, (_) => _syncWatchClock());

    // Get arguments
    if (Get.arguments is ContentModel) {
      videoModel = Get.arguments;
      initializeVideo();
    } else {
      hasError(true);
      isBuffering(false);
      errorMessage("No video data provided");
    }

    // Set up PiP mode change handler (Android) so we get callbacks when user exits PiP
    if (Platform.isAndroid) {
      platform.setMethodCallHandler((MethodCall call) async {
        if (call.method == 'onPipModeChanged') {
          final bool newPipMode = call.arguments as bool;
          if (isPipModeOn.value != newPipMode) {
            isPipModeOn.value = newPipMode;
            if (!newPipMode) {
              await Future.delayed(const Duration(milliseconds: 300));
              LiveStream().emit(VIDEO_PLAYER_REFRESH_EVENT);
            }
          }
        }
      });
    }
  }

  Future<void> initializeVideo() async {
    // Check device support before initializing
    if (!isSupportedDevice.value) {
      hasError(true);
      errorMessage('Device not supported');
      stage(VideoPlayerStage.error);
      return;
    }

    try {
      stage(VideoPlayerStage.loading);
      hasError(false);
      errorMessage('');

      // Parse Intro/Outro
      _parseIntroOutro();

      if (!isFromDownloads && videoModel.details.type.toLowerCase() != VideoType.liveTv) {
        await _authorizeVodPlayback();
      }

      // Set initial quality only after Laravel authorizes the device and profile.
      currentQuality(videoModel.defaultQuality);

      // Skip ads if playing from downloads
      if (!isFromDownloads && videoModel.isAdsAvailable) {
        final duration = parseDuration(videoModel.details.duration);
        adManager.initialize(
          videoModel,
          totalDuration: duration,
        );

        // Wait for first ad or timeout (max 2 seconds)
        await Future.any(
          [
            adManager.isFirstAdReady.stream.firstWhere((ready) => ready),
            Future.delayed(const Duration(seconds: 2)),
          ],
        );

        // Play first pre-roll ad if available
        if (adManager.preRollAds.isNotEmpty) {
          stage(VideoPlayerStage.adPlaying);
          await adManager.playNextPreRollAd();

          // Wait for ad to finish, then play remaining pre-rolls
          await _waitForAdToFinish();

          // Play remaining pre-roll ads
          while (adManager.preRollAds.isNotEmpty) {
            await adManager.playNextPreRollAd();
            await _waitForAdToFinish();
          }
        }
      }

      // Initialize Player
      Duration? startAt;

      isBuffering(true);
      if (isFromDownloads) {
        (String, String) downloadedFiles = await hiveService.getFileTypeForDownloadedContent(videoModel.id);
        if (isClosed) return;
        if (downloadedFiles.$2.isNotEmpty && downloadedFiles.$1.isNotEmpty) {
          currentVideoUrl(downloadedFiles.$2);
          currentVideoType(downloadedFiles.$1.toLowerCase());
        }

        // Get saved position from Hive
        final savedItem = hiveService.getContentFromContentBox(videoModel.id);
        if (savedItem != null && savedItem.watchedDuration > 0) {
          startAt = Duration(seconds: savedItem.watchedDuration);
        }
      } else {
        currentVideoUrl(videoModel.defaultQuality.url);
        currentVideoType(videoModel.defaultQuality.urlType.toLowerCase());
        startAt = parseDuration(videoModel.details.watchedDuration);
      }

      if (isClosed) return;

      await playerManager
          .initialize(
        url: currentVideoUrl.value,
        type: currentVideoType.value,
        startAt: startAt,
        thumbnail: videoModel.details.thumbnailImage,
        adBreaks: getAllAdBreaks(),
        drmConfig: _drmConfig,
      )
          .then(
        (value) {
          isInitialized(true);
          isBuffering(false);
          stage(VideoPlayerStage.playing);
        },
      ).catchError(
        (error) {
          hasError(true);
          isBuffering(false);
          errorMessage(locale.value.videoNotFound);
          stage(VideoPlayerStage.error);
          _reportDiagnostics(eventType: 'startup_failed', errorCode: 'unknown_error');
        },
      );

      if (isClosed) return;

      WakelockPlus.enable();

      // Ensure playback starts
      await playerManager.play();

      if (videoModel.subtitleList.any((element) => element.isDefaultLanguage.getBoolInt())) {
        currentSubtitle(videoModel.subtitleList.firstWhere((element) => element.isDefaultLanguage.getBoolInt()));
        playerManager.setSubtitle(currentSubtitle.value.subtitleFileURL);
      }

      if (videoModel.details.watchedDuration.isEmpty && !isFromDownloads && isLoggedIn.value) {
        if (videoModel.isOneTimePurchase)
          CoreServiceApis.startDate(
            request: {
              ApiRequestKeys.entertainmentIdKey: videoModel.playbackContentId,
              ApiRequestKeys.entertainmentTypeKey: videoModel.details.type,
              ApiRequestKeys.userIdKey: loginUserData.value.id,
            },
          );

        CoreServiceApis.storeViewDetails(
          request: {
            ApiRequestKeys.entertainmentIdKey: videoModel.playbackContentId,
            ApiRequestKeys.entertainmentTypeKey: videoModel.details.type,
            ApiRequestKeys.userIdKey: loginUserData.value.id,
          },
        );
      }
    } catch (e) {
      hasError(true);
      errorMessage(e.toString());
      isBuffering(false);
      stage(VideoPlayerStage.error);
      _reportDiagnostics(eventType: 'startup_failed', errorCode: 'unknown_error');
    }
  }

  Future<void> _authorizeVodPlayback() async {
    if (!isLoggedIn.value || loginUserData.value.id < 1) {
      throw Exception('Sign in and select a viewing profile before playback.');
    }
    final profileId = selectedAccountProfile.value.id;
    if (profileId < 1) {
      throw Exception('Select a viewing profile before playback.');
    }
    final contentType = videoModel.details.type.toLowerCase();
    if (![VideoType.movie, VideoType.tvshow, VideoType.episode, VideoType.video].contains(contentType)) {
      throw Exception('This content type is not supported for protected playback.');
    }

    final contentId = videoModel.playbackContentId;
    if (contentId.isEmpty) {
      throw Exception('The content identifier is missing. Reload the title and try again.');
    }
    final authorization = await CoreServiceApis.authorizePlayback(
      contentId: contentId,
      type: contentType,
      profileId: profileId,
    );
    videoModel.videoQualities = authorization.videoQualities
        .map(VideoData.fromQualityJson)
        .toList(growable: false);
    if (authorization.subtitles.isNotEmpty) {
      videoModel.subtitleList = authorization.subtitles.map(SubtitleModel.fromJson).toList();
    }
    _playbackSessionId = authorization.sessionId;
    _mediaVersion = authorization.mediaVersion;
    _drmConfig = authorization.drm;
    AnalyticsTelemetryService.instance.track(
      category: 'playback',
      type: 'playback_started',
      appId: Platform.isAndroid || Platform.isIOS ? 'mobile' : 'tv',
      playbackSessionId: authorization.sessionId,
      contentType: contentType,
      contentId: contentId,
      profileId: profileId,
      mediaVersion: authorization.mediaVersion,
      playbackSpeed: 1.0,
      positionSeconds: playerManager.currentPosition.value.inSeconds,
    );
    _startPlaybackHeartbeat();
  }

  void _trackPlaybackLifecycle(
    String eventType, {
    int? positionSeconds,
    int? bufferMs,
    String? resolution,
    Map<String, dynamic>? metadata,
  }) {
    final sessionId = _playbackSessionId;
    if (sessionId == null || sessionId.isEmpty || isFromDownloads) return;
    AnalyticsTelemetryService.instance.track(
      category: 'playback',
      type: eventType,
      appId: Platform.isAndroid || Platform.isIOS ? 'mobile' : 'tv',
      playbackSessionId: sessionId,
      contentType: videoModel.details.type.toLowerCase(),
      contentId: videoModel.playbackContentId,
      profileId: selectedAccountProfile.value.id > 0 ? selectedAccountProfile.value.id : null,
      mediaVersion: _mediaVersion ?? 'v1',
      playbackSpeed: 1.0,
      positionSeconds: positionSeconds ?? playerManager.currentPosition.value.inSeconds,
      bufferMs: bufferMs,
      resolution: resolution,
      metadata: metadata,
    );
  }

  void _startPlaybackHeartbeat() {
    _playbackHeartbeat?.cancel();
    _watchClock.reset();
    _reportedSeconds = 0;
    _syncWatchClock();
    _playbackHeartbeat = Timer.periodic(const Duration(seconds: 15), (timer) {
      final sessionId = _playbackSessionId;
      final elapsed = _watchClock.elapsed.inSeconds;
      final played = elapsed - _reportedSeconds;
      if (sessionId != null && played > 0) {
        _reportedSeconds = elapsed;
        AnalyticsTelemetryService.instance.track(
          category: 'playback',
          type: 'playback_heartbeat',
          appId: Platform.isAndroid || Platform.isIOS ? 'mobile' : 'tv',
          playbackSessionId: sessionId,
          contentType: videoModel.details.type.toLowerCase(),
          contentId: videoModel.playbackContentId,
          profileId: selectedAccountProfile.value.id > 0 ? selectedAccountProfile.value.id : null,
          mediaVersion: _mediaVersion ?? 'v1',
          playbackSpeed: 1.0,
          positionSeconds: playerManager.currentPosition.value.inSeconds,
          watchedSeconds: played.clamp(0, 300).toInt(),
        );
      }
      if (timer.tick % 3 == 0) {
        unawaited(_refreshPlaybackSession());
      }
    });
  }

  Future<void> _refreshPlaybackSession() async {
    final sessionId = _playbackSessionId;
    if (sessionId == null || _isRefreshingPlayback || isClosed) return;
    _isRefreshingPlayback = true;
    try {
      final mediaUrl = await CoreServiceApis.refreshPlaybackSession(
        sessionId,
        onDrmRenewed: (drm) {
          if (!isClosed && _playbackSessionId == sessionId) _drmConfig = drm;
        },
      );
      if (isClosed || _playbackSessionId != sessionId) return;
      if (mediaUrl != null && mediaUrl.isNotEmpty && mediaUrl != currentVideoUrl.value && !isClosed && isInitialized.value) {
        final wasPlaying = playerManager.isPlaying.value;
        final format = currentVideoType.value.toLowerCase() == 'dash' ||
                Uri.tryParse(mediaUrl)?.path.toLowerCase().endsWith('.mpd') == true
            ? 'dash'
            : 'hls';
        currentVideoUrl(mediaUrl);
        currentVideoType(format);
        currentQuality(VideoData(urlType: format.toUpperCase(), url: mediaUrl, quality: 'Auto'));
        await playerManager.initialize(
          url: mediaUrl,
          type: format,
          startAt: playerManager.currentPosition.value,
          thumbnail: videoModel.details.thumbnailImage,
          adBreaks: getAllAdBreaks(),
          drmConfig: _drmConfig,
        );
        if (isClosed || _playbackSessionId != sessionId) return;
        if (wasPlaying) {
          await playerManager.play();
        } else {
          await playerManager.pause();
        }
      }
    } catch (error) {
      if (!isClosed && _playbackSessionId == sessionId) {
        _playbackHeartbeat?.cancel();
        await playerManager.stop();
        hasError(true);
        errorMessage('Playback access expired or was revoked. Please start playback again.');
        stage(VideoPlayerStage.error);
        _reportDiagnostics(errorCode: 'license_error');
      }
    } finally {
      _isRefreshingPlayback = false;
    }
  }

  Future<void> _endPlaybackSession() async {
    _playbackHeartbeat?.cancel();
    _playbackHeartbeat = null;
    final sessionId = _playbackSessionId;
    final mediaVer = _mediaVersion ?? 'v1';
    _playbackSessionId = null;
    _mediaVersion = null;
    if (sessionId == null) return;
    AnalyticsTelemetryService.instance.track(
      category: 'playback',
      type: 'playback_ended',
      appId: Platform.isAndroid || Platform.isIOS ? 'mobile' : 'tv',
      playbackSessionId: sessionId,
      contentType: videoModel.details.type.toLowerCase(),
      contentId: videoModel.playbackContentId,
      profileId: selectedAccountProfile.value.id > 0 ? selectedAccountProfile.value.id : null,
      mediaVersion: mediaVer,
      positionSeconds: playerManager.currentPosition.value.inSeconds,
    );
    await AnalyticsTelemetryService.instance.flush();
    try {
      await CoreServiceApis.endPlaybackSession(sessionId);
    } catch (error) {
      log('Unable to close playback session cleanly: $error');
    }
  }

  void _parseIntroOutro() {
    if (videoModel.details.introStartsAt.isNotEmpty) {
      introStart = parseDuration(videoModel.details.introStartsAt);
    }
    if (videoModel.details.introEndsAt.isNotEmpty) {
      introEnd = parseDuration(videoModel.details.introEndsAt);
    }
  }

  DecorationImage? getThumbnailImage() {
    final url = videoModel.details.thumbnailImage;
    if (url.isNotEmpty && !url.contains("/data/user")) {
      return DecorationImage(
        image: NetworkImage(url),
        fit: BoxFit.cover,
        colorFilter: ColorFilter.mode(appScreenBackgroundDark.withValues(alpha: 0.4), BlendMode.darken),
      );
    } else if (url.contains("/data/user") && File(url).existsSync()) {
      return DecorationImage(
        image: FileImage(File(url)),
        fit: BoxFit.cover,
        colorFilter: ColorFilter.mode(appScreenBackgroundDark.withValues(alpha: 0.4), BlendMode.darken),
      );
    }
    return null;
  }

  Duration? parseDuration(String? durationString) {
    if (durationString == null || durationString.isEmpty) return null;
    try {
      var parts = durationString.split(':');
      if (parts.length == 3) {
        return Duration(
          hours: int.parse(parts[0]),
          minutes: int.parse(parts[1]),
          seconds: int.parse(parts[2].split('.')[0]),
        );
      } else if (parts.length == 2) {
        return Duration(
          minutes: int.parse(parts[0]),
          seconds: int.parse(parts[1].split('.')[0]),
        );
      }
    } catch (e) {
      log("Error parsing duration: $e");
    }
    return null;
  }

  /// Waits for the current ad to finish playing
  Future<void> _waitForAdToFinish() async {
    await adManager.isAdPlaying.stream.firstWhere((playing) => !playing);
  }

  List<Duration> getAllAdBreaks() {
    List<Duration> breaks = [];

    // Add Mid-rolls
    for (var ad in adManager.midRollAds) {
      if (ad.startAtSeconds != null) {
        breaks.add(Duration(seconds: ad.startAtSeconds!));
      }
    }

    // Add Overlays (if they should be marked on timeline)
    for (var ad in adManager.overlayAds) {
      if (ad.startTime > 0) {
        breaks.add(Duration(seconds: ad.startTime));
      }
    }

    // Sort breaks
    breaks.sort();

    return breaks;
  }

  //endregion

  //region Save Progress
  Future<void> saveContentToContinueWatch() async {
    if (videoModel.playbackContentId.isNotEmpty && !isFromDownloads && (videoModel.details.type == VideoType.episode || videoModel.details.type == VideoType.movie || videoModel.details.type == VideoType.video)) {
      String watchedTime = '';
      String totalWatchedTime = '';
      if (playerManager.currentPosition.value.inSeconds == playerManager.currentVideoDuration.value.inSeconds) {
        return;
      }
      if (playerManager.currentPosition.value != Duration.zero) {
        watchedTime = _formatDuration(playerManager.currentPosition.value);
        totalWatchedTime = _formatDuration(playerManager.currentVideoDuration.value);
      }

      if (watchedTime.isEmpty || totalWatchedTime.isEmpty) {
        return;
      }

      await CoreServiceApis.saveContinueWatch(
        request: {
          ApiRequestKeys.entertainmentIdKey: videoModel.serverEntertainmentId,
          ApiRequestKeys.watchedTimeKey: watchedTime,
          ApiRequestKeys.totalWatchedTimeKey: totalWatchedTime,
          ApiRequestKeys.entertainmentTypeKey: getTypeForContinueWatch(type: videoModel.details.type.toLowerCase()),
          if (selectedAccountProfile.value.id != 0) ApiRequestKeys.profileIdKey: selectedAccountProfile.value.id,
          if (videoModel.details.type.toLowerCase() == VideoType.episode) ApiRequestKeys.episodeIdKey: videoModel.playbackContentId,
        },
      ).catchError((e) {
        log("Error ==> $e");
        throw e;
      });
    }
  }

  String _formatDuration(Duration duration) {
    String twoDigits(int n) => n.toString().padLeft(2, "0");
    String twoDigitMinutes = twoDigits(duration.inMinutes.remainder(60));
    String twoDigitSeconds = twoDigits(duration.inSeconds.remainder(60));
    return "${twoDigits(duration.inHours)}:$twoDigitMinutes:$twoDigitSeconds";
  }

  Future<void> _saveOfflineProgress() async {
    if (!isFromDownloads) return;
    try {
      final item = hiveService.contentBox.get(videoModel.id);
      if (item != null) {
        final int durationSec = playerManager.currentVideoDuration.value.inSeconds <= 0 ? 1 : playerManager.currentVideoDuration.value.inSeconds;
        final int positionSec = playerManager.currentPosition.value.inSeconds.clamp(0, durationSec);
        final double percent = ((positionSec / durationSec) * 100).clamp(0, 100).toDouble();
        item.watchedDuration = positionSec;
        item.totalDuration = durationSec;
        item.watchedProgress = percent;
        await hiveService.saveContent(item);
      }
    } catch (_) {}
  }

  Future<void> _markOfflineCompleted() async {
    if (!isFromDownloads) return;
    final item = hiveService.contentBox.get(videoModel.id);
    if (item != null) {
      item.watchedDuration = playerManager.currentPosition.value.inSeconds;
      item.totalDuration = playerManager.currentVideoDuration.value.inSeconds;
      item.watchedProgress = calculatePendingPercentage(
        playerManager.currentVideoDuration.value.toString(),
        playerManager.currentVideoDuration.value.toString(),
      ).$1;
      await hiveService.saveContent(item);
    }
  }

  //endregion

  //region PlayBack Controls
  Future<void> play() {
    _trackPlaybackLifecycle('playback_resumed');
    return playerManager.play();
  }

  Future<void> pause() {
    _trackPlaybackLifecycle('playback_paused');
    return playerManager.pause();
  }

  Future<void> seekTo(Duration pos) {
    _trackPlaybackLifecycle('playback_seeked', positionSeconds: pos.inSeconds);
    return playerManager.seekTo(pos);
  }

  Future<void> skipIntro() async {
    if (introEnd != null) {
      await seekTo(introEnd!);
      showSkipIntro(false);
    }
  }

  Future<void> playNextEpisode() async {
    if (remainingEpisodes.isEmpty) return;

    // Stop current playback
    await playerManager.stop();

    await getEpisodeContentData(episodeData: remainingEpisodes.first);
  }

  //endregion

  //region Quality Control
  Future<void> changeQuality(VideoData videoData) async {
    if (currentQuality.value.quality == videoData.quality) return;

    // Pause current playback
    if (playerManager.currentPosition.value != Duration.zero) {
      await playerManager.pause();
    }

    // Update quality
    currentQuality(videoData);
    currentVideoUrl(videoData.url);
    currentVideoType(videoData.urlType.toLowerCase());
    _trackPlaybackLifecycle('playback_quality_changed', resolution: videoData.quality);

    // Re-initialize player with new quality
    isBuffering(true);
    await playerManager
        .initialize(
      url: currentVideoUrl.value,
      type: currentVideoType.value.toLowerCase(),
      startAt: playerManager.currentPosition.value,
      thumbnail: videoModel.details.thumbnailImage,
      adBreaks: getAllAdBreaks(),
      drmConfig: _drmConfig,
    )
        .then(
      (value) async {
        isBuffering(false);
      },
    ).catchError(
      (error) {
        hasError(true);
        isBuffering(false);
        errorMessage(locale.value.videoNotFound);
        stage(VideoPlayerStage.error);
        _reportDiagnostics(errorCode: 'network_error');
      },
    );
  }

  //endregion

  //region Event Handlers
  // --- Event Handlers ---

  void _onProgress(Duration pos, Duration dur) {
    if (introStart != null && introEnd != null) {
      if (pos >= introStart! && pos <= introEnd!) {
        if (!showSkipIntro.value) {
          showSkipIntro(true);
        }
      } else {
        if (showSkipIntro.value) {
          showSkipIntro(false);
        }
      }
    }

    // Check for Next Episode
    if (remainingEpisodes.isNotEmpty && isInitialized.value && dur.inSeconds > 0) {
      // Show next episode prompt 30 seconds before end
      if (dur - pos <= const Duration(seconds: 30)) {
        if (!showNextEpisode.value) {
          showNextEpisode(true);
          thumbnailController.start(() {
            playNextEpisode();
          });
        }
      } else {
        if (showNextEpisode.value) {
          showNextEpisode(false);
          if (thumbnailController.countdown.value > 0) {
            thumbnailController.reset();
          }
        }
      }
    }

    // Update Subtitle
    subtitleText(playerManager.currentSubtitle.value);

    // Notify AdManager
    adManager.onContentProgress(pos, dur);

    // Save Progress Periodically (every 10 seconds)
    if ((pos - _lastSavedPosition).inSeconds.abs() >= 10) {
      _lastSavedPosition = pos;
      if (isFromDownloads) _saveOfflineProgress();
    }
  }

  void _onPlayerEvent(String event) {
    if (event == 'ended') {
      _handleVideoEnd();
      return;
    }

    if (event.startsWith('adBreak:')) {
      // Pause video
      playerManager.pause();

      stage(VideoPlayerStage.adPlaying);
      return;
    }

    if (event == 'error') {
      hasError(true);
      errorMessage('An error occurred while playing the video.');
      stage(VideoPlayerStage.error);
      _reportDiagnostics(errorCode: 'decoder_error');
      _trackPlaybackLifecycle('playback_error', metadata: <String, dynamic>{'error_code': 'decoder_error'});
    }
  }

  void _handleBufferingChanged(bool buffering) {
    if (!isInitialized.value || isFromDownloads) return;
    if (buffering) {
      _rebufferStartTime ??= DateTime.now();
      _trackPlaybackLifecycle('playback_buffering_started');
    } else if (_rebufferStartTime != null) {
      final durationMs = DateTime.now().difference(_rebufferStartTime!).inMilliseconds;
      _rebufferStartTime = null;
      if (durationMs > 0) {
        _reportDiagnostics(
          eventType: 'rebuffered',
          durationMs: durationMs,
        );
        _trackPlaybackLifecycle('playback_buffering_ended', bufferMs: durationMs);
      }
    }
  }

  void _reportDiagnostics({
    String? errorCode,
    String? eventType,
    int? durationMs,
  }) {
    final sessionId = _playbackSessionId;
    if (sessionId == null || sessionId.isEmpty || isFromDownloads) return;
    unawaited(
      CoreServiceApis.reportPlaybackDiagnostics(
        sessionId: sessionId,
        errorCode: errorCode,
        eventType: eventType,
        durationMs: durationMs,
        quality: currentQuality.value.quality,
      ).catchError((_) {}),
    );
  }

  Future<void> _handleVideoEnd() async {
    if (adManager.postRollAds.isNotEmpty && !isFromDownloads) {
      stage(VideoPlayerStage.adPlaying);
      // Play all post-rolls
      while (adManager.postRollAds.isNotEmpty) {
        await adManager.playNextPostRollAd();
        await _waitForAdToFinish();
      }
    }

    if (!isFromDownloads) {
      _trackPlaybackLifecycle(
        'playback_completed',
        positionSeconds: playerManager.currentPosition.value.inSeconds,
      );
      unawaited(AnalyticsTelemetryService.instance.flush());
      storeViewCompleted();
    }
    if (isFromDownloads) await _markOfflineCompleted();
  }

  Future<void> storeViewCompleted() async {
    final Map<String, dynamic> request = {
      ApiRequestKeys.entertainmentIdKey: videoModel.playbackContentId,
      ApiRequestKeys.userIdKey: loginUserData.value.id,
      ApiRequestKeys.entertainmentTypeKey: videoModel.details.type,
      ApiRequestKeys.profileIdKey: selectedAccountProfile.value.id,
    };

    await CoreServiceApis.saveViewCompleted(request: request);
  }

  //endregion

  //region Next Episode
  Future<void> getEpisodeContentData({bool showLoader = true, required PosterDataModel episodeData}) async {
    showNextEpisode(false);
    playerManager.isBuffering(true);
    playerManager.currentPosition(Duration.zero);
    playerManager.currentVideoDuration(Duration.zero);

    stage(VideoPlayerStage.loading);

    await CoreServiceApis.getContentDetails(
      contentId: episodeData.entertainmentServerId,
      type: episodeData.details.type,
    ).whenComplete(() {
      playerManager.isBuffering(false);
      stage(VideoPlayerStage.playing);
    }).then(
      (value) {
        videoModel = value;
        onEpisodeChanged?.call(value);
        remainingEpisodes.removeWhere((element) => element.id == episodeData.id);
        _parseIntroOutro();
        thumbnailController.reset();
        update([videoModel, remainingEpisodes]);
        if (videoModel.details.hasContentAccess.getBoolInt())
          initializeVideo();
        else {
          SystemChrome.setEnabledSystemUIMode(SystemUiMode.edgeToEdge);
          SystemChrome.setPreferredOrientations([DeviceOrientation.portraitUp]);
        }
      },
    );
  }

  //endregion

  //region Cleanup & App Lifecycle
  // --- Lifecycle ---

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.paused ||
        state == AppLifecycleState.inactive) {
      if (Platform.isAndroid && !adManager.isAdPlaying.value) {
        _enterPipOnBackground();
        return;
      }
      pause();
      if (adManager.isAdPlaying.value) {
        adManager.playerManager.pauseAd();
      }
      if (playerManager.isPlaying.value) {
        playerManager.pause();
      }
    } else if (state == AppLifecycleState.resumed) {
      if (isPipModeOn.value) return; // Video kept playing in PiP, no need to resume
      if (adManager.isAdPlaying.value) {
        adManager.playerManager.resumeAd();
      }
      if (playerManager.isPlaying.value) {
        playerManager.play();
      }
    }
  }

  /// Tries to enter Picture-in-Picture on Android when app goes to background.
  /// Returns true if PiP was entered (caller should not pause); false otherwise.
  Future<void> _enterPipOnBackground() async {
    try {
      final bool isPipEnabled =
          await platform.invokeMethod<bool>('showNativeView') ?? false;
      if (isPipEnabled) {
        isPipModeOn.value = true;
      } else {
        pause();
        if (playerManager.isPlaying.value) playerManager.pause();
      }
    } catch (_) {
      pause();
      if (playerManager.isPlaying.value) playerManager.pause();
    }
  }

  @override
  void didChangeMetrics() {
    super.didChangeMetrics();
  }

  @override
  Future<void> onClose() async {
    if (isLoggedIn.value) {
      await saveContentToContinueWatch();
      await _saveOfflineProgress();
    }

    await _endPlaybackSession();

    _watchWorker?.dispose();
    _watchClock.stop();
    _bufferingWorker?.dispose();
    playerManager.dispose();
    adManager.dispose();
    thumbnailController.onClose();

    WakelockPlus.disable();
    WidgetsBinding.instance.removeObserver(this);
    SystemChrome.setEnabledSystemUIMode(SystemUiMode.edgeToEdge);
    SystemChrome.setPreferredOrientations([
      DeviceOrientation.portraitUp,
    ]);
    super.onClose();
  }
//endregion
}
