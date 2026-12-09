import 'dart:convert';
import 'dart:io';

import '../../core/services/astera_http_client.dart';

class ExtensionPresence {
  const ExtensionPresence({
    required this.extension,
    required this.name,
    required this.state,
    required this.label,
    required this.peer,
    required this.direction,
    required this.elapsedSeconds,
  });

  final String extension;
  final String name;
  final String state;
  final String label;
  final String peer;
  final String direction;
  final int elapsedSeconds;

  factory ExtensionPresence.fromJson(Map<String, dynamic> json) {
    return ExtensionPresence(
      extension: json['extension'] as String? ?? '',
      name: json['name'] as String? ?? '',
      state: json['state'] as String? ?? 'offline',
      label: json['label'] as String? ?? 'Çevrimdışı',
      peer: json['peer'] as String? ?? '',
      direction: json['direction'] as String? ?? '',
      elapsedSeconds: (json['elapsed_seconds'] as num?)?.toInt() ?? 0,
    );
  }
}

class CallIdentityPrivacy {
  const CallIdentityPrivacy({
    this.maskIncomingNumber = false,
    this.maskOutgoingNumber = false,
    this.showShortNumbers = true,
  });

  final bool maskIncomingNumber;
  final bool maskOutgoingNumber;
  final bool showShortNumbers;

  factory CallIdentityPrivacy.fromJson(Map<String, dynamic> json) {
    return CallIdentityPrivacy(
      maskIncomingNumber: json['mask_incoming_number'] as bool? ?? false,
      maskOutgoingNumber: json['mask_outgoing_number'] as bool? ?? false,
      showShortNumbers: json['show_short_numbers'] as bool? ?? true,
    );
  }

  bool masks(String direction) =>
      direction == 'incoming' ? maskIncomingNumber : maskOutgoingNumber;
}

class CrmUrlTrigger {
  const CrmUrlTrigger({
    required this.urlTemplate,
    required this.trigger,
    required this.numberFormat,
    required this.minDigits,
    required this.department,
    required this.extension,
    required this.accessToken,
    required this.panelHost,
  });

  final String urlTemplate;
  final String trigger;
  final String numberFormat;
  final int minDigits;
  final String department;
  final String extension;
  final String accessToken;
  final String panelHost;

  factory CrmUrlTrigger.fromJson(
    Map<String, dynamic> json, {
    required String panelHost,
  }) {
    return CrmUrlTrigger(
      urlTemplate: json['url_template'] as String? ?? '',
      trigger: json['trigger'] as String? ?? 'ring',
      numberFormat: json['number_format'] as String? ?? 'digits',
      minDigits: (json['min_digits'] as num?)?.toInt() ?? 7,
      department: json['department'] as String? ?? '',
      extension: json['extension'] as String? ?? '',
      accessToken: json['access_token'] as String? ?? '',
      panelHost: panelHost,
    );
  }
}

class PresenceService {
  CrmUrlTrigger? lastUrlTrigger;
  final Map<String, CallIdentityPrivacy> privacyBySipUser = {};

  Future<List<ExtensionPresence>> fetch({
    required String apiUrl,
    required String sipUser,
    required String authUser,
    required String password,
  }) async {
    // URL tetikleme yetkisi her istekte santralden yeniden alınır. Bir önceki
    // hesabın/isteğin CRM ayarı hata halinde kesinlikle kullanılmamalıdır.
    lastUrlTrigger = null;
    if (apiUrl.isEmpty) {
      throw StateError('Meşguliyet API URL gerekli.');
    }
    if (sipUser.isEmpty || password.isEmpty) {
      throw StateError('SIP kayıt bilgileri bulunamadı.');
    }
    final baseUri = Uri.tryParse(apiUrl);
    if (baseUri == null || !baseUri.hasScheme) {
      throw FormatException('Meşguliyet API URL geçersiz.');
    }
    final uri = baseUri.replace(
      queryParameters: {
        ...baseUri.queryParameters,
        'sip_user': sipUser,
        '_ts': DateTime.now().millisecondsSinceEpoch.toString(),
      },
    );
    final client = createAsteraHttpClient();
    try {
      final request = await client.getUrl(uri);
      final credentials = base64Encode(
        utf8.encode('${authUser.isEmpty ? sipUser : authUser}:$password'),
      );
      request.headers.set(
        HttpHeaders.authorizationHeader,
        'Basic $credentials',
      );
      request.headers.set(HttpHeaders.cacheControlHeader, 'no-cache');
      final response = await request.close().timeout(
        const Duration(seconds: 15),
      );
      final body = await utf8.decoder.bind(response).join();
      final json = jsonDecode(body) as Map<String, dynamic>;
      if (response.statusCode != HttpStatus.ok || json['ok'] != true) {
        throw HttpException(
          json['error'] as String? ?? 'Meşguliyet bilgisi alınamadı.',
          uri: uri,
        );
      }
      final trigger = json['url_trigger'];
      lastUrlTrigger = trigger is Map<String, dynamic>
          ? CrmUrlTrigger.fromJson(trigger, panelHost: baseUri.host)
          : null;
      final privacy = json['privacy'];
      privacyBySipUser[sipUser] = privacy is Map<String, dynamic>
          ? CallIdentityPrivacy.fromJson(privacy)
          : const CallIdentityPrivacy();
      final extensions = json['extensions'] as List<dynamic>? ?? const [];
      if (json['presence_ok'] == false && lastUrlTrigger == null) {
        throw HttpException(
          json['presence_error'] as String? ??
              'AMI meşguliyet bilgisi alınamadı.',
          uri: uri,
        );
      }
      return extensions
          .map(
            (item) => ExtensionPresence.fromJson(item as Map<String, dynamic>),
          )
          .where((item) => item.extension.isNotEmpty)
          .toList();
    } finally {
      client.close(force: true);
    }
  }
}
