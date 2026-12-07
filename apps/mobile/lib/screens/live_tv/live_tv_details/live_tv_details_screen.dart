import 'package:flutter/material.dart';
import 'package:get/get.dart';
import 'package:nb_utils/nb_utils.dart';
import 'package:swann_ott/components/app_no_data_widget.dart';
import 'package:swann_ott/components/cached_image_widget.dart';
import 'package:swann_ott/components/shimmer_widget.dart';
import 'package:swann_ott/main.dart';
import 'package:swann_ott/screens/content/components/content_poster_component.dart';
import 'package:swann_ott/screens/content/model/content_model.dart';
import 'package:swann_ott/screens/live_tv/live_tv_details/live_tv_details_controller.dart';
import 'package:swann_ott/screens/live_tv/live_tv_details/live_tv_details_shimmer_screen.dart';
import 'package:swann_ott/screens/live_tv/model/live_tv_schedule_model.dart';
import 'package:swann_ott/utils/colors.dart';
import 'package:swann_ott/utils/common_base.dart';
import 'package:swann_ott/utils/constants.dart';
import 'package:swann_ott/utils/empty_error_state_widget.dart';
import 'package:swann_ott/video_players/video_screen.dart';

import '../../../components/app_scaffold.dart';
import '../../../utils/common_functions.dart';

class LiveContentDetailsScreen extends StatelessWidget {
  final LiveContentDetailsController contentDetailsController = Get.find<LiveContentDetailsController>();

  LiveContentDetailsScreen({super.key});

  @override
  Widget build(BuildContext context) {
    return Obx(
      () => NewAppScaffold(
        scrollController: contentDetailsController.scrollController,
        applyLeadingBackButton: !isPipModeOn.value,
        hideAppBar: isPipModeOn.value,
        currentPage: 1.obs,
        isLoading: contentDetailsController.isLoading,
        scaffoldBackgroundColor: appScreenBackgroundDark,
        expandedHeight: Get.height * 0.35,
        collapsedHeight: Get.height * 0.24,
        onRefresh: contentDetailsController.onSwipeRefresh,
        topbarChild: contentDetailsController.showShimmer.value
            ? ShimmerWidget(
                height: Get.height * 0.45,
                width: Get.width,
              )
            : contentDetailsController.hasContent
                ? Stack(
                    alignment: AlignmentDirectional.bottomEnd,
                    children: [
                      CachedImageWidget(
                        height: Get.height * 0.45,
                        width: Get.width,
                        fit: BoxFit.cover,
                        url: contentDetailsController.content.value!.details.thumbnailImage,
                      ),
                      IgnorePointer(
                        ignoring: true,
                        child: Container(
                          height: Get.height * 0.45,
                          width: Get.width,
                          foregroundDecoration: BoxDecoration(
                            gradient: LinearGradient(
                              colors: [
                                black.withValues(alpha: 0.001),
                                black.withValues(alpha: 0.002),
                                black.withValues(alpha: 1),
                              ],
                              begin: Alignment.topCenter,
                              end: Alignment.bottomCenter,
                            ),
                          ),
                        ),
                      ),
                    ],
                  )
                : const Offstage(),
        body: Obx(
          () => SnapHelperWidget<ContentModel>(
            future: contentDetailsController.contentFuture.value,
            loadingWidget: const LiveTvDetailsShimmerScreen(),
            errorBuilder: (error) {
              return AppNoDataWidget(
                height: Get.height * 0.24,
                title: error,
                retryText: locale.value.reload,
                imageWidget: const ErrorStateWidget(),
              ).center().visible(!contentDetailsController.isLoading.value);
            },
            onSuccess: (data) {
              return Obx(
                () {
                  if (contentDetailsController.content.value != null) {
                    return Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      spacing: 16,
                      children: [
                        if (contentDetailsController.content.value!.details.category.isNotEmpty)
                          Text(
                            contentDetailsController.content.value!.details.category,
                            style: commonSecondaryTextStyle(),
                          ),
                        Text(
                          data.details.name,
                          style: boldTextStyle(size: ResponsiveSize.getFontSize(Constants.labelTextSize)),
                        ),
                        watchNowButton(
                          contentData: contentDetailsController.content.value!,
                          onPaymentReturnCallBack: () {
                            contentDetailsController.onSwipeRefresh();
                          },
                          callBack: () {
                            Get.to(
                              () => VideoScreen(isFromDownloads: false),
                              arguments: contentDetailsController.content.value,
                            );
                          },
                        ),
                        if (data.details.description.isNotEmpty) ...[
                          readMoreTextWidget(data.details.description),
                        ],
                        if (contentDetailsController.nowPlayingSchedule != null ||
                            contentDetailsController.nextSchedule != null)
                          _buildNowAndNextCard(
                            nowItem: contentDetailsController.nowPlayingSchedule,
                            nextItem: contentDetailsController.nextSchedule,
                          ),
                        if (contentDetailsController.content.value!.isSuggestedContentAvailable)
                          Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            spacing: 16,
                            children: [
                              Text(locale.value.suggestedChannels, style: boldTextStyle()),
                              AnimatedWrap(
                                runSpacing: getDynamicSpacing().$2,
                                spacing: getDynamicSpacing().$2,
                                listAnimationType: commonListAnimationType,
                                alignment: WrapAlignment.start,
                                itemCount: contentDetailsController.content.value!.suggestedContent.length,
                                itemBuilder: (context, index) {
                                  final suggestedContent = contentDetailsController.content.value!.suggestedContent[index];
                                  return ContentListComponent(
                                    isHorizontalList: true,
                                    contentData: suggestedContent,
                                    onTap: () {
                                      contentDetailsController.argumentData = suggestedContent;
                                      contentDetailsController.update([contentDetailsController.argumentData]);
                                      contentDetailsController.getLiveShowDetail();
                                      contentDetailsController.scrollController.animateTo(
                                        0,
                                        duration: Duration(milliseconds: 300),
                                        curve: Curves.easeOut,
                                      );
                                    },
                                  );
                                },
                              )
                            ],
                          )
                      ],
                    );
                  }
                  return AppNoDataWidget(
                    title: locale.value.noChannelDetails,
                    subTitle: locale.value.channelInformationIsNotAvailable,
                    retryText: locale.value.reload,
                    imageWidget: const ErrorStateWidget(),
                    onRetry: contentDetailsController.onSwipeRefresh,
                  ).center().visible(!contentDetailsController.isLoading.value);
                },
              );
            },
          ),
        ),
      ),
    );
  }

  Widget _buildNowAndNextCard({
    LiveTvScheduleItem? nowItem,
    LiveTvScheduleItem? nextItem,
  }) {
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.all(14),
      decoration: boxDecorationDefault(
        color: cardDarkColor,
        borderRadius: radius(8),
        border: Border.all(color: borderColorDark),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        spacing: 10,
        children: [
          Text('Now & Next', style: boldTextStyle(size: 15)),
          if (nowItem != null)
            Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Container(
                  padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
                  decoration: BoxDecoration(
                    color: appColorPrimary,
                    borderRadius: radius(4),
                  ),
                  child: Text('NOW', style: boldTextStyle(size: 11, color: white)),
                ),
                10.width,
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(nowItem.title, style: boldTextStyle(size: 14)),
                      if (nowItem.formattedTimeRange.isNotEmpty)
                        Text(
                          nowItem.formattedTimeRange,
                          style: commonSecondaryTextStyle(size: 12),
                        ),
                    ],
                  ),
                ),
              ],
            ),
          if (nextItem != null)
            Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Container(
                  padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
                  decoration: BoxDecoration(
                    color: borderColorDark,
                    borderRadius: radius(4),
                  ),
                  child: Text('NEXT', style: boldTextStyle(size: 11, color: white)),
                ),
                10.width,
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(nextItem.title, style: commonPrimaryTextStyle(size: 14)),
                      if (nextItem.formattedTimeRange.isNotEmpty)
                        Text(
                          nextItem.formattedTimeRange,
                          style: commonSecondaryTextStyle(size: 12),
                        ),
                    ],
                  ),
                ),
              ],
            ),
        ],
      ),
    );
  }
}