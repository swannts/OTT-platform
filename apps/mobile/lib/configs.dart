// ignore_for_file: constant_identifier_names

import 'dart:io';

import 'package:flutter/foundation.dart' show kReleaseMode;
import 'package:country_picker/country_picker.dart';
import 'package:swann_ott/generated/assets.dart';

const _appBrandName = String.fromEnvironment('APP_BRAND_NAME');
const _appName = String.fromEnvironment('APP_NAME');
const APP_NAME = _appBrandName != '' ? _appBrandName : _appName;
const APP_MINI_LOGO_URL = Assets.assetsAppMiniLogo;
const APP_LOGO_URL = Assets.assetsAppLoader;
const APP_FONT_FAMILY = 'Roboto';
const DEFAULT_LANGUAGE = 'en';
const AUTO_SLIDER_SECOND = 6000;
const CUSTOM_AD_AUTO_SLIDER_SECOND_VIDEO = 30000;
const CUSTOM_AD_AUTO_SLIDER_SECOND_IMAGE = 30000;
const LIVE_AUTO_SLIDER_SECOND = 5;

const API_VERSION = 3;

/// Consumption-only mode disables in-app checkout and RevenueCat initialization
/// for app-store-distributed builds while preserving account sign-in and playback.
// All paid purchases are handled by the Bangladesh SSLCOMMERZ web checkout.
// Keep in-app payment SDKs disabled even if an older build pipeline still
// passes CONSUMPTION_ONLY_MODE=false.
const bool CONSUMPTION_ONLY_MODE = true;

///DO NOT ADD SLASH HERE
String DOMAIN_URL = const String.fromEnvironment('DOMAIN_URL', defaultValue: '');

/// Optional API-only override for deployments where the customer API is hosted
/// separately from media, account links, and other assets on DOMAIN_URL.
const String CUSTOMER_API_URL = String.fromEnvironment('CUSTOMER_API_URL');

bool isInReview = false;

String get baseUrlKeyName => Platform.isAndroid ? 'developingBaseUrl' : 'developingBaseUrl';

String get BASE_URL {
  final apiUrl = CUSTOMER_API_URL.trim();
  if (kReleaseMode) {
    final uri = Uri.tryParse(apiUrl);
    if (uri == null || uri.scheme != 'https' || uri.host.isEmpty ||
        uri.hasQuery || uri.hasFragment || uri.userInfo.isNotEmpty) {
      throw StateError('Release builds require an HTTPS CUSTOMER_API_URL including the API base path.');
    }
  }
  if (apiUrl.isEmpty) return '$DOMAIN_URL/api/';
  return apiUrl.endsWith('/') ? apiUrl : '$apiUrl/';
}

const APP_APPSTORE_URL = String.fromEnvironment('APP_APPSTORE_URL', defaultValue: '');
const APP_PLAY_STORE_URL = String.fromEnvironment('APP_PLAY_STORE_URL', defaultValue: '');

///LOCAL VIDEO TYPE URL
String get LOCAL_VIDEO_DOMAIN_URL => '$DOMAIN_URL/storage/swann-laravel/';

//Note: For FIREBASE_CLIENT_ID ---> Go to android/app/google-services.json
// - Find press ctrl+F and look for "client_type": 3
// "client_id" in same object has be pasted here

String get FIREBASE_CLIENT_ID => Platform.isAndroid
    ? const String.fromEnvironment('ANDROID_FIREBASE_CLIENT_ID')
    : const String.fromEnvironment('IOS_FIREBASE_CLIENT_ID');

//region RazorPay
const String commonSupportedCurrency = 'BDT';
//endregion

//region  PAYSTACK
const String payStackCurrency = "NGN";
//endregion

// PAYPAl
const String payPalSupportedCurrency = 'USD';
//endregion

//ADs
//Live keys
// //Android
const INTERSTITIAL_AD_ID = String.fromEnvironment('ANDROID_INTERSTITIAL_AD_ID', defaultValue: '');
const BANNER_AD_ID = String.fromEnvironment('ANDROID_BANNER_AD_ID', defaultValue: '');

// //IOS
const IOS_INTERSTITIAL_AD_ID = String.fromEnvironment('IOS_INTERSTITIAL_AD_ID', defaultValue: '');
const IOS_BANNER_AD_ID = String.fromEnvironment('IOS_BANNER_AD_ID', defaultValue: '');


//region defaultCountry
Country get defaultCountry => Country(
      phoneCode: '91',
      countryCode: 'IN',
      e164Sc: 91,
      geographic: true,
      level: 1,
      name: 'India',
      example: '23456789',
      displayName: 'India (IN) [+91]',
      displayNameNoCountryCode: 'India (IN)',
      e164Key: '91-IN-0',
      fullExampleWithPlusSign: '+919123456789',
    );
//endregion
