import 'dart:async';

import 'package:astera_sip/astera_sip.dart';
import 'package:astera_softphone/core/models/app_config.dart';
import 'package:astera_softphone/core/services/app_logger.dart';
import 'package:astera_softphone/sip/services/registration_controller.dart';
import 'package:flutter_test/flutter_test.dart';

class _FakeSip extends AsteraSip {
  final registrationController =
      StreamController<RegistrationEvent>.broadcast();
  final callController = StreamController<CallEvent>.broadcast();
  final registered = <String>[];
  String? calledAccountId;

  @override
  Stream<RegistrationEvent> get registrationEvents =>
      registrationController.stream;

  @override
  Stream<CallEvent> get callEvents => callController.stream;

  @override
  Future<void> initialize({int localSipPort = 0}) async {}

  @override
  Future<void> register(SipAccount account) async {
    registered.add(account.id);
  }

  @override
  Future<void> makeCall(String destination, {required String accountId}) async {
    calledAccountId = accountId;
  }

  @override
  Future<void> dispose() async {
    await registrationController.close();
    await callController.close();
  }
}

const _config = AppConfig(
  apiBaseUrl: 'https://127.0.0.1',
  server: '',
  port: 5060,
  transport: SipTransport.udp,
  username: '',
  authUsername: '',
  displayName: '',
  localSipPort: 0,
);

void main() {
  test('routes independent registration and call events by ids', () async {
    final sip = _FakeSip();
    final controller = RegistrationController(
      sip: sip,
      logger: AppLogger(),
      config: _config,
    );
    await controller.initialize();

    sip.registrationController.add(
      const RegistrationEvent(
        accountId: 'a',
        state: RegistrationState.registered,
        statusCode: 200,
        detail: 'OK',
      ),
    );
    sip.registrationController.add(
      const RegistrationEvent(
        accountId: 'b',
        state: RegistrationState.registrationFailed,
        statusCode: 403,
        detail: 'Forbidden',
      ),
    );
    sip.callController.add(
      const CallEvent(
        accountId: 'b',
        callId: 'call-7',
        state: CallState.incoming,
        remoteUri: 'sip:2002@example.test',
        statusCode: 0,
        detail: 'Incoming',
      ),
    );
    await Future<void>.delayed(Duration.zero);

    expect(
      controller.registrationEvents['a']?.state,
      RegistrationState.registered,
    );
    expect(
      controller.registrationEvents['b']?.state,
      RegistrationState.registrationFailed,
    );
    expect(controller.callEvents['call-7']?.accountId, 'b');

    await controller.makeCall('3003', accountId: 'a');
    expect(sip.calledAccountId, 'a');
    controller.configureIdentityPrivacy(
      'b',
      maskIncoming: true,
      maskOutgoing: false,
    );
    const incoming = CallEvent(
      accountId: 'b',
      callId: 'call-8',
      state: CallState.incoming,
      remoteUri: 'sip:05321234567@example.test',
      statusCode: 0,
      detail: 'Incoming',
    );
    sip.callController.add(incoming);
    await Future<void>.delayed(Duration.zero);
    expect(controller.callEvent.remoteUri, 'sip:0532123****@example.test');
    expect(
      controller.visibleRemoteUri(incoming, incoming: true),
      'sip:0532123****@example.test',
    );
    expect(controller.rawCallEvents['call-8']?.remoteUri, incoming.remoteUri);
    await controller.shutdown();
  });

  test('masks call identity independently for each account', () async {
    final sip = _FakeSip();
    final controller = RegistrationController(
      sip: sip,
      logger: AppLogger(),
      config: _config,
    );
    await controller.initialize();
    controller.configureIdentityPrivacy(
      'private',
      maskIncoming: true,
      maskOutgoing: false,
    );

    sip.callController.add(
      const CallEvent(
        accountId: 'private',
        callId: 'hidden-call',
        state: CallState.incoming,
        remoteUri: '"Customer" <sip:905551112233@example.test>',
        statusCode: 0,
        detail: 'Incoming',
      ),
    );
    sip.callController.add(
      const CallEvent(
        accountId: 'public',
        callId: 'visible-call',
        state: CallState.incoming,
        remoteUri: 'sip:2002@example.test',
        statusCode: 0,
        detail: 'Incoming',
      ),
    );
    await Future<void>.delayed(Duration.zero);

    expect(
      controller.callEvents['hidden-call']?.remoteUri,
      '"Customer" <sip:90555111****@example.test>',
    );
    expect(
      controller.rawCallEvents['hidden-call']?.remoteUri,
      '"Customer" <sip:905551112233@example.test>',
    );
    expect(
      controller.visibleRemoteUri(
        controller.callEvents['hidden-call']!,
        incoming: true,
      ),
      '"Customer" <sip:90555111****@example.test>',
    );
    expect(
      controller.callEvents['visible-call']?.remoteUri,
      'sip:2002@example.test',
    );
    await controller.shutdown();
  });
}
