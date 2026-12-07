import 'dart:async';

import 'package:get/get.dart';
import 'package:swann_ott/controllers/base_controller.dart';
import 'package:swann_ott/screens/live_tv/model/live_tv_dashboard_response.dart';
import 'package:swann_ott/screens/live_tv/model/live_tv_schedule_model.dart';

import '../../network/core_api.dart';

class LiveTVController extends BaseController<LiveChannelDashboardResponse> {
  RxBool showShimmer = false.obs;
  RxList<LiveTvScheduleItem> schedules = <LiveTvScheduleItem>[].obs;

  @override
  void onInit() {
    initScrollListener();
    super.onInit();
  }

  @override
  void onReady() {
    getLiveDashboardDetail(startTimer: true);
  }

  ///Get Live Dashboard List
  Future<void> getLiveDashboardDetail({bool showLoader = true, bool startTimer = false}) async {
    showShimmer(showLoader);
    await getContent(
      contentApiCall: () => CoreServiceApis.getLiveDashboard(),
      showLoader: showLoader,
      onSuccess: (data) {
        unawaited(_loadSchedules());
      },
    ).whenComplete(() => showShimmer(false));
  }

  Future<void> _loadSchedules() async {
    try {
      final items = await CoreServiceApis.getLiveTvSchedules();
      schedules.assignAll(items);
    } catch (_) {
      schedules.clear();
    }
  }
}