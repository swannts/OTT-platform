import 'dart:async';

import 'package:flutter/material.dart';
import 'package:get/get.dart';
import 'package:nb_utils/nb_utils.dart';
import 'package:swann_ott/controllers/base_controller.dart';
import 'package:swann_ott/main.dart';
import 'package:swann_ott/screens/content/model/content_model.dart';
import 'package:swann_ott/screens/coupon/model/coupon_list_model.dart';
import 'package:swann_ott/screens/payment/model/payment_model.dart';
import 'package:swann_ott/screens/subscription/subscription_controller.dart';
import 'package:swann_ott/utils/constants.dart';

import '../../network/core_api.dart';
import '../../utils/common_base.dart';
import '../coupon/coupon_list_controller.dart';
import '../subscription/model/subscription_plan_model.dart';

class PaymentController extends BaseController {
  RxBool showCoupon = false.obs;
  RxBool isPaymentLoading = false.obs;
  RxList<PaymentSetting> originalPaymentList = RxList();
  Rx<SubscriptionPlanModel> selectPlan = SubscriptionPlanModel().obs;
  RxDouble price = 0.0.obs;
  RxDouble discount = 0.0.obs;
  RxDouble rentPrice = 0.0.obs;
  RxBool isRent = false.obs;
  RxBool isTrialEligible = false.obs;
  RxInt trialDays = 0.obs;
  RxBool trialRequiresPaymentMethod = false.obs;
  RxString trialReason = ''.obs;
  RxBool trialCanPurchasePaid = true.obs;
  RxBool useTrial = true.obs;
  RxBool hasTrialEligibilityLoaded = false.obs;
  Rx<PaymentSetting> selectPayment = PaymentSetting().obs;
  ContentData contentData = ContentData();
  ContentModel contentModel =
      ContentModel(details: ContentData(), downloadData: DownloadDataModel());
  RentalData rentalData = RentalData();

  Rx<Future<RxBool>> paymentListFuture = Future(() => false.obs).obs;

  // Coupon
  CouponListController couponController = CouponListController();

  @override
  void onInit() {
    final args = Get.arguments;
    if (args is List && args.isNotEmpty) {
      if (args[0] is ContentModel) {
        contentModel = (args[0] as ContentModel);
        contentData = (args[0] as ContentModel).details;
        contentData.id = (args[0] as ContentModel).id;
        update([contentData]);
      }
      if (args[1] is SubscriptionPlanModel) {
        selectPlan.value = args[1] as SubscriptionPlanModel;
        price.value = args[2];
        discount.value = args[3];
      } else if (args[1] is RentalData) {
        rentalData = (args[1] as RentalData);
        update([rentalData]);
        rentPrice.value = rentalData.discountedPrice.validate().toDouble();
        discount.value = rentalData.discount.toDouble();
        isRent.value = true;
      }
    }
    allApisCalls();
    super.onInit();
  }

  bool get isTrialSelected =>
      !isRent.value && isTrialEligible.value && useTrial.value;

  Future<void> allApisCalls() async {
    /// Fetch Coupon List
    fetchCouponList();
    await Future.wait([
      getAppConfigurations(),
      fetchTrialEligibility(),
    ]);
  }

  Future<void> fetchTrialEligibility() async {
    if (isRent.value || selectPlan.value.planId <= 0 || !isLoggedIn.value) {
      return;
    }
    try {
      final data =
          await CoreServiceApis.getTrialEligibility(selectPlan.value.planId);
      isTrialEligible(data['eligible'] == true);
      trialDays(
          (data['trial_days'] is num) ? (data['trial_days'] as num).toInt() : 0);
      trialRequiresPaymentMethod(data['requires_payment_method'] == true);
      trialReason((data['reason'] as String?) ?? '');
      trialCanPurchasePaid(data['can_purchase_paid'] != false);
      hasTrialEligibilityLoaded(true);
    } catch (error) {
      log('Trial eligibility error: $error');
    }
  }

  Future<void> fetchCouponList() async {
    if (isRent.value) return;
    setLoading(true);
    await couponController
        .getListData(selectedPlanId: selectPlan.value.planId.toString())
        .then((value) {
      couponController.listContent.removeWhere((coupon) =>
          coupon.discountType == Tax.fixed &&
          coupon.discount.validate().toDouble() >=
              selectPlan.value.totalPrice.toDouble());
      setLoading(false);
    }).onError((error, stackTrace) {
      setLoading(false);
      log('Coupon List Error: ${error.toString()}');
    });
  }

  Future<void> getAppConfigurations() async {
    isPaymentLoading(true);
    setLoading(true);
    originalPaymentList.clear();
    showCoupon(false);
    paymentListFuture(Future.value(true.obs));
    setLoading(false);
    isPaymentLoading(false);
  }

  ///Get Payment List
  Future<RxBool> getPayment({bool showLoader = true}) async {
    originalPaymentList.clear();
    isPaymentLoading(false);
    return true.obs;
  }

  void handlePaymentSelection(PaymentSetting data) {
    selectPayment.value = data;
    showCoupon(!isRent.value);
    update([selectPayment]);
  }

  /// handle Payment Click

  void handlePayNowClick(BuildContext context, VoidCallback onSuccess) {
    toast('Purchases are available on the NOOR website. This app is for streaming.');
  }

  Future<void> restoreInAppPurchases() async {
    toast('Purchase restoration is managed through your account on the NOOR website.');
  }

  void removeAppliedCoupon({bool isDataFetch = true}) {
    if (isRent.value) return;
    couponController.appliedCouponData.value.isCouponApplied = false;
    couponController.appliedCouponData.value = CouponDataModel();
    SubscriptionController subscriptionController =
        Get.find<SubscriptionController>();
    subscriptionController.calculateTotalPrice();

    /// Fetch Coupon List
    if (isDataFetch) fetchCouponList();
  }

  @override
  void onClose() {
    removeAppliedCoupon();
    super.onClose();
  }
}
