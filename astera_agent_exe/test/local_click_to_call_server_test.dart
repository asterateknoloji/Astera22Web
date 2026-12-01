import 'dart:convert';
import 'dart:io';

import 'package:astera_softphone/core/call/local_click_to_call_server.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  test('normalizes reasonable phone characters and rejects unsafe input', () {
    expect(normalizeClickToCallNumber('+90 (532) 123-45.67'), '+905321234567');
    expect(normalizeClickToCallNumber('*123#'), '*123#');
    expect(
      () => normalizeClickToCallNumber('0532; shutdown'),
      throwsFormatException,
    );
    expect(() => normalizeClickToCallNumber(''), throwsFormatException);
  });

  test('supports GET, JSON POST, form POST and CORS preflight', () async {
    final calls = <String>[];
    final port = await _availablePort();
    final server = LocalClickToCallServer(
      onCall: (number) async => calls.add(number),
    );
    await server.start(port);
    final client = HttpClient();

    final getResponse = await (await client.getUrl(
      Uri.parse(
        'http://127.0.0.1:$port/call?number='
        '${Uri.encodeQueryComponent('+90 (532) 123-45-67')}',
      ),
    )).close();
    expect(getResponse.statusCode, HttpStatus.accepted);
    expect(getResponse.headers.value('access-control-allow-origin'), '*');
    await getResponse.drain<void>();

    final jsonRequest = await client.postUrl(
      Uri.parse('http://127.0.0.1:$port/call'),
    );
    jsonRequest.headers.contentType = ContentType.json;
    jsonRequest.write(jsonEncode({'number': '444 0 123'}));
    final jsonResponse = await jsonRequest.close();
    expect(jsonResponse.statusCode, HttpStatus.accepted);
    await jsonResponse.drain<void>();

    final formRequest = await client.postUrl(
      Uri.parse('http://localhost:$port/call'),
    );
    formRequest.headers.contentType = ContentType(
      'application',
      'x-www-form-urlencoded',
    );
    formRequest.write('number=${Uri.encodeQueryComponent('*123#')}');
    final formResponse = await formRequest.close();
    expect(formResponse.statusCode, HttpStatus.accepted);
    await formResponse.drain<void>();

    final optionsRequest = await client.openUrl(
      'OPTIONS',
      Uri.parse('http://127.0.0.1:$port/call'),
    );
    final optionsResponse = await optionsRequest.close();
    expect(optionsResponse.statusCode, HttpStatus.noContent);
    expect(
      optionsResponse.headers.value('access-control-allow-private-network'),
      'true',
    );
    await optionsResponse.drain<void>();

    expect(calls, ['+905321234567', '4440123', '*123#']);
    client.close(force: true);
    await server.stop();
  });

  test('returns clear errors for invalid numbers and busy softphone', () async {
    final port = await _availablePort();
    final server = LocalClickToCallServer(
      onCall: (_) async {
        throw const LocalClickToCallException('Softphone kayıtlı değil.');
      },
    );
    await server.start(port);
    final client = HttpClient();

    final invalid = await (await client.getUrl(
      Uri.parse('http://127.0.0.1:$port/call?number=abc'),
    )).close();
    expect(invalid.statusCode, HttpStatus.badRequest);
    final invalidBody = jsonDecode(await utf8.decoder.bind(invalid).join());
    expect(invalidBody['ok'], isFalse);

    final unavailable = await (await client.getUrl(
      Uri.parse('http://127.0.0.1:$port/call?number=1234'),
    )).close();
    expect(unavailable.statusCode, HttpStatus.conflict);
    final unavailableBody = jsonDecode(
      await utf8.decoder.bind(unavailable).join(),
    );
    expect(unavailableBody['error'], 'Softphone kayıtlı değil.');

    client.close(force: true);
    await server.stop();
  });
}

Future<int> _availablePort() async {
  final socket = await ServerSocket.bind(InternetAddress.loopbackIPv4, 0);
  final port = socket.port;
  await socket.close();
  return port;
}
