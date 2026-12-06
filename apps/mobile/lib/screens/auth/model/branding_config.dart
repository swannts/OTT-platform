import 'package:swann_ott/configs.dart';

class BrandingConfig {
  final String platformName;
  final String businessName;
  final String? description;
  final String? supportEmail;
  final String? supportPhone;
  final String? copyrightText;

  const BrandingConfig({
    this.platformName = APP_NAME,
    this.businessName = APP_NAME,
    this.description,
    this.supportEmail,
    this.supportPhone,
    this.copyrightText,
  });

  factory BrandingConfig.fallback() => const BrandingConfig(
        platformName: APP_NAME,
        businessName: APP_NAME,
      );

  factory BrandingConfig.fromJson(Map<String, dynamic> json) {
    final rawPlatform = json['platform_name'] is String ? (json['platform_name'] as String).trim() : '';
    final rawBusiness = json['business_name'] is String ? (json['business_name'] as String).trim() : '';

    return BrandingConfig(
      platformName: rawPlatform.isNotEmpty ? rawPlatform : APP_NAME,
      businessName: rawBusiness.isNotEmpty ? rawBusiness : APP_NAME,
      description: json['description'] is String ? json['description'] as String : null,
      supportEmail: json['support_email'] is String ? json['support_email'] as String : null,
      supportPhone: json['support_phone'] is String ? json['support_phone'] as String : null,
      copyrightText: json['copyright_text'] is String ? json['copyright_text'] as String : null,
    );
  }
}
