import 'dart:async';
import 'dart:convert';
import 'dart:io';

typedef LocalCallHandler = Future<void> Function(String number);

class LocalClickToCallException implements Exception {
  const LocalClickToCallException(this.message);

  final String message;

  @override
  String toString() => message;
}

class LocalClickToCallServer {
  LocalClickToCallServer({required LocalCallHandler onCall}) : _onCall = onCall;

  final LocalCallHandler _onCall;
  HttpServer? _server;

  int? get port => _server?.port;
  bool get isRunning => _server != null;

  Future<int> start(int port) async {
    if (port < 1 || port > 65535) {
      throw const LocalClickToCallException(
        'Click-to-call portu 1-65535 arasında olmalıdır.',
      );
    }
    if (_server?.port == port) return port;
    try {
      final nextServer = await HttpServer.bind(
        InternetAddress.loopbackIPv4,
        port,
        shared: false,
      );
      final previousServer = _server;
      _server = nextServer;
      unawaited(
        nextServer.forEach((request) => unawaited(_handle(request))).catchError(
          (Object _) {
            // Individual request failures are returned by _handle.
          },
        ),
      );
      await previousServer?.close(force: true);
      return nextServer.port;
    } on SocketException catch (error) {
      throw LocalClickToCallException(
        '$port portu açılamadı. Port başka bir uygulama tarafından '
        'kullanılıyor olabilir. (${error.osError?.message ?? error.message})',
      );
    }
  }

  Future<void> stop() async {
    final server = _server;
    _server = null;
    await server?.close(force: true);
  }

  Future<void> _handle(HttpRequest request) async {
    try {
      _addCorsHeaders(request.response);
      if (!_hasAllowedHost(request)) {
        await _send(request.response, HttpStatus.forbidden, {
          'ok': false,
          'error': 'Yalnızca localhost erişimine izin verilir.',
        });
        return;
      }
      if (request.method == 'OPTIONS') {
        request.response
          ..statusCode = HttpStatus.noContent
          ..headers.set('Access-Control-Max-Age', '600');
        await request.response.close();
        return;
      }
      if (request.uri.path != '/call') {
        await _send(request.response, HttpStatus.notFound, {
          'ok': false,
          'error': 'Endpoint bulunamadı. /call kullanın.',
        });
        return;
      }
      if (request.method != 'GET' && request.method != 'POST') {
        request.response.headers.set('Allow', 'GET, POST, OPTIONS');
        await _send(request.response, HttpStatus.methodNotAllowed, {
          'ok': false,
          'error': 'Yalnızca GET ve POST desteklenir.',
        });
        return;
      }

      final rawNumber = request.method == 'GET'
          ? request.uri.queryParameters['number']
          : await _readPostNumber(request);
      final number = normalizeClickToCallNumber(rawNumber);
      await _onCall(number);
      await _send(request.response, HttpStatus.accepted, {
        'ok': true,
        'number': number,
        'message': 'Arama başlatıldı.',
      });
    } on FormatException catch (error) {
      await _send(request.response, HttpStatus.badRequest, {
        'ok': false,
        'error': error.message,
      });
    } on LocalClickToCallException catch (error) {
      await _send(request.response, HttpStatus.conflict, {
        'ok': false,
        'error': error.message,
      });
    } catch (error) {
      await _send(request.response, HttpStatus.internalServerError, {
        'ok': false,
        'error': 'Arama başlatılamadı: $error',
      });
    }
  }

  bool _hasAllowedHost(HttpRequest request) {
    final host = request.headers.host?.trim().toLowerCase();
    return host == 'localhost' || host == '127.0.0.1';
  }

  Future<String?> _readPostNumber(HttpRequest request) async {
    final body = await utf8.decoder
        .bind(request)
        .join()
        .timeout(const Duration(seconds: 3));
    if (body.length > 4096) {
      throw const FormatException('İstek gövdesi çok büyük.');
    }
    final contentType = request.headers.contentType;
    if (contentType?.mimeType == 'application/json') {
      final value = jsonDecode(body);
      if (value is! Map) {
        throw const FormatException('JSON gövdesi bir nesne olmalıdır.');
      }
      return value['number']?.toString();
    }
    return Uri.splitQueryString(body)['number'];
  }

  void _addCorsHeaders(HttpResponse response) {
    response.headers
      ..set('Access-Control-Allow-Origin', '*')
      ..set('Access-Control-Allow-Methods', 'GET, POST, OPTIONS')
      ..set(
        'Access-Control-Allow-Headers',
        'Content-Type, Accept, X-Requested-With',
      )
      ..set('Access-Control-Allow-Private-Network', 'true')
      ..set('Cache-Control', 'no-store')
      ..set('X-Content-Type-Options', 'nosniff');
  }

  Future<void> _send(
    HttpResponse response,
    int statusCode,
    Map<String, Object> body,
  ) async {
    response.headers.contentType ??= ContentType.json;
    response.statusCode = statusCode;
    response.write(jsonEncode(body));
    await response.close();
  }
}

String normalizeClickToCallNumber(String? raw) {
  final value = raw?.trim() ?? '';
  if (value.isEmpty) {
    throw const FormatException('Telefon numarası gerekli.');
  }
  if (value.length > 64) {
    throw const FormatException('Telefon numarası çok uzun.');
  }
  if (!RegExp(r'^\+?[0-9*#().\s-]+$').hasMatch(value)) {
    throw const FormatException(
      'Numara yalnızca rakam, +, *, #, boşluk, parantez, nokta ve tire içerebilir.',
    );
  }
  final normalized = value.replaceAll(RegExp(r'[().\s-]'), '');
  if (normalized.length > 32 ||
      normalized.replaceFirst(RegExp(r'^\+'), '').isEmpty) {
    throw const FormatException('Telefon numarası 1-32 karakter olmalıdır.');
  }
  return normalized;
}
