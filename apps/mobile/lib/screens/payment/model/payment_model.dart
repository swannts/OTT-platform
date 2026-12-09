class PaymentSetting {
  int id;
  String title;
  String type;

  PaymentSetting({this.id = -1, this.title = '', this.type = ''});

  factory PaymentSetting.fromJson(Map<String, dynamic> json) => PaymentSetting(
        id: json['id'] is num ? (json['id'] as num).toInt() : -1,
        title: json['title'] is String ? json['title'] as String : '',
        type: json['type'] is String ? json['type'] as String : '',
      );

  Map<String, dynamic> toJson() => {'id': id, 'title': title, 'type': type};
}
