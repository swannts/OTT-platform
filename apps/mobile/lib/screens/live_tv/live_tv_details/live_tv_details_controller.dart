import 'dart:async';

import 'package:get/get.dart';
import 'package:swann_ott/controllers/base_controller.dart';
import 'package:swann_ott/screens/content/model/content_model.dart';
import 'package:swann_ott/screens/live_tv/model/live_tv_schedule_model.dart';

import '../../../network/core_api.dart';

class LiveContentDetailsController extends BaseController<ContentModel> {
  RxBool showShimmer = false.obs;
  PosterDataModel argumentData = PosterDataModel(details: ContentData());
  RxList<LiveTvScheduleItem> schedules = <LiveTvScheduleItem>[].obs;

  LiveTvScheduleItem? get nowPlayingSchedule {
    if (schedules.isEmpty) return null;
    for (final item in schedules) {
      if (item.isLiveNow) return item;
    }
    return null;
  }

  LiveTvScheduleItem? get nextSchedule {
    if (schedules.isEmpty) return null;
    final nowItem = nowPlayingSchedule;
    for (final item in schedules) {
      if (nowItem != null && item.id == nowItem.id) continue;
      if (!item.isLiveNow) return item;
    }
    return null;
  }

  @override
  void onInit() {
    initScrollListener();
    if (Get.arguments is PosterDataModel) {
      argumentData = Get.arguments as PosterDataModel;
      update([argumentData]);
      getLiveShowDetail(showLoader: false);
    }

    super.onInit();
  }

  ///Get Live SHow List
  Future<void> getLiveShowDetail({bool showLoader = true}) async {
    if (argumentData.id < 0) return;
    showShimmer(!showLoader);
    setLoading(showLoader);

    await getContent(
      showLoader: showLoader,
      contentApiCall: () => CoreServiceApis.getLiveContentDetails(contentId: argumentData.id),
      onSuccess: (data) {
        content(data);
        unawaited(_loadChannelSchedules(argumentData.id.toString()));
      },
    ).whenComplete(() => showShimmer(false));
  }

  Future<void> _loadChannelSchedules(String channelId) async {
    try {
      final items = await CoreServiceApis.getLiveTvSchedules(channelId: channelId);
      schedules.assignAll(items);
    } catch (_) {
      schedules.clear();
    }
  }
}