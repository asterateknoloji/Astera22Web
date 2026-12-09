import 'dart:convert';
import 'dart:io';

import '../../core/services/astera_http_client.dart';
import '../models/agent_session.dart';

class AgentApiException implements Exception {
  const AgentApiException(this.message, {this.statusCode = 0});

  final String message;
  final int statusCode;

  @override
  String toString() => message;
}

class AgentApiClient {
  AgentApiClient({required String baseUrl, HttpClient? client})
    : _baseUrl = _normalizeBaseUrl(baseUrl),
      _client = client ?? createAsteraHttpClient();

  final String _baseUrl;
  final HttpClient _client;
  String? _token;

  String get baseUrl => _baseUrl;
  bool get authenticated => _token != null;

  static String _normalizeBaseUrl(String value) {
    final trimmed = value.trim().replaceAll(RegExp(r'/+$'), '');
    final uri = Uri.tryParse(trimmed);
    if (uri == null || uri.scheme != 'https' || uri.host.isEmpty) {
      throw const FormatException('Geçerli bir HTTPS santral adresi girin.');
    }
    return trimmed;
  }

  Uri _uri(String action, [Map<String, String> query = const {}]) => Uri.parse(
    '$_baseUrl/Agent/desktop_api.php',
  ).replace(queryParameters: {'action': action, ...query});

  Future<List<Map<String, dynamic>>> departments() async {
    final data = await _request('GET', _uri('departments'));
    return _mapList(data['departments']);
  }

  Future<List<Map<String, dynamic>>> agents(String deptId) async {
    final data = await _request(
      'GET',
      _uri('agents', {'dept_id': deptId}),
    );
    return _mapList(data['agents']);
  }

  Future<AgentSession> login({
    required String deptId,
    required String username,
    required String password,
    required String deviceId,
  }) async {
    final data = await _request(
      'POST',
      _uri('login'),
      body: {
        'dept_id': deptId,
        'username': username,
        'password': password,
        'device_id': deviceId,
      },
    );
    final session = AgentSession.fromJson(data);
    _token = session.token;
    return session;
  }

  Future<Map<String, dynamic>> snapshot() =>
      _request('GET', _uri('snapshot'));

  Future<Map<String, dynamic>> startBreak(int breakTypeId) => _request(
    'POST',
    _uri('start_break'),
    body: {'break_type_id': breakTypeId},
  );

  Future<Map<String, dynamic>> endBreak() =>
      _request('POST', _uri('end_break'));

  Future<void> logout() async {
    if (_token == null) return;
    try {
      await _request('POST', _uri('logout'));
    } finally {
      _token = null;
    }
  }

  Future<Map<String, dynamic>> _request(
    String method,
    Uri uri, {
    Map<String, Object?>? body,
  }) async {
    final request = method == 'POST'
        ? await _client.postUrl(uri)
        : await _client.getUrl(uri);
    request.headers.set(HttpHeaders.acceptHeader, 'application/json');
    if (_token != null) {
      request.headers.set(HttpHeaders.authorizationHeader, 'Bearer $_token');
    }
    if (body != null) {
      request.headers.contentType = ContentType.json;
      request.write(jsonEncode(body));
    }
    final response = await request.close();
    final text = await utf8.decoder.bind(response).join();
    Map<String, dynamic> payload;
    try {
      payload = Map<String, dynamic>.from(jsonDecode(text) as Map);
    } catch (_) {
      throw AgentApiException(
        'Santral geçersiz bir yanıt verdi.',
        statusCode: response.statusCode,
      );
    }
    if (response.statusCode < 200 ||
        response.statusCode >= 300 ||
        payload['ok'] != true) {
      throw AgentApiException(
        payload['error'] as String? ?? 'İşlem tamamlanamadı.',
        statusCode: response.statusCode,
      );
    }
    return Map<String, dynamic>.from(payload['data'] as Map? ?? const {});
  }

  static List<Map<String, dynamic>> _mapList(Object? value) =>
      (value as List<dynamic>? ?? const [])
          .map((item) => Map<String, dynamic>.from(item as Map))
          .toList();

  void close() => _client.close(force: true);
}
