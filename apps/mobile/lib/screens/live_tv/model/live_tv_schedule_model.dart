import 'package:intl/intl.dart';

class LiveTvScheduleItem {
  final int id;
  final int channelId;
  final String channelName;
  final String title;
  final String titleBn;
  final String description;
  final String descriptionBn;
  final String programType;
  final String status;
  final DateTime? startsAt;
  final DateTime? endsAt;

  const LiveTvScheduleItem({
    this.id = -1,
    this.channelId = -1,
    this.channelName = '',
    this.title = '',
    this.titleBn = '',
    this.description = '',
    this.descriptionBn = '',
    this.programType = '',
    this.status = '',
    this.startsAt,
    this.endsAt,
  });

  factory LiveTvScheduleItem.fromJson(Map<String, dynamic> json) {
    return LiveTvScheduleItem(
      id: json['id'] is int ? json['id'] as int : int.tryParse('${json['id']}') ?? -1,
      channelId: json['channel_id'] is int ? json['channel_id'] as int : int.tryParse('${json['channel_id']}') ?? -1,
      channelName: json['channel_name'] is String ? json['channel_name'] as String : '',
      title: json['title'] is String ? json['title'] as String : '',
      titleBn: json['title_bn'] is String ? json['title_bn'] as String : '',
      description: json['description'] is String ? json['description'] as String : '',
      descriptionBn: json['description_bn'] is String ? json['description_bn'] as String : '',
      programType: json['program_type'] is String ? json['program_type'] as String : '',
      status: json['status'] is String ? json['status'] as String : '',
      startsAt: json['starts_at'] is String ? DateTime.tryParse(json['starts_at'] as String)?.toLocal() : null,
      endsAt: json['ends_at'] is String ? DateTime.tryParse(json['ends_at'] as String)?.toLocal() : null,
    );
  }

  bool get isLiveNow {
    if (status.toLowerCase() == 'live') return true;
    final now = DateTime.now();
    if (startsAt != null && endsAt != null) {
      return !now.isBefore(startsAt!) && now.isBefore(endsAt!);
    }
    return false;
  }

  String get formattedTimeRange {
    if (startsAt == null || endsAt == null) return '';
    final formatter = DateFormat('HH:mm');
    return '${formatter.format(startsAt!)} - ${formatter.format(endsAt!)}';
  }
}
