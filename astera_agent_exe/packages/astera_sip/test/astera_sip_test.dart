import 'package:flutter_test/flutter_test.dart';
import 'package:astera_sip/astera_sip.dart';
import 'package:astera_sip/astera_sip_platform_interface.dart';
import 'package:astera_sip/astera_sip_method_channel.dart';
import 'package:plugin_platform_interface/plugin_platform_interface.dart';

class MockAsteraSipPlatform
    with MockPlatformInterfaceMixin
    implements AsteraSipPlatform {
  SipAccount? registeredAccount;
  String? outgoingAccountId;
  String? outgoingDestination;

  @override
  Stream<RegistrationEvent> get registrationEvents => const Stream.empty();

  @override
  Stream<CallEvent> get callEvents => const Stream.empty();

  @override
  Future<void> initialize({int localSipPort = 0}) async {}

  @override
  Future<void> register(SipAccount account) async {
    registeredAccount = account;
  }

  @override
  Future<void> unregister(String accountId) async {}

  @override
  Future<void> saveCredential(String accountId, String password) async {}

  @override
  Future<String?> readCredential(String accountId) async => null;

  @override
  Future<void> deleteCredential(String accountId) async {}

  @override
  Future<void> makeCall(String destination, {required String accountId}) async {
    outgoingAccountId = accountId;
    outgoingDestination = destination;
  }

  @override
  Future<void> answerCall() async {}
  @override
  Future<void> rejectCall() async {}
  @override
  Future<void> hangupCall() async {}
  @override
  Future<void> sendDtmf(String digit) async {}
  @override
  Future<void> playDialTone(String digit) async {}
  @override
  Future<void> setHold(bool hold) async {}
  @override
  Future<void> setMuted(bool muted) async {}
  @override
  Future<void> transferCall(String destination) async {}
  @override
  Future<void> setMicrophoneLevel(double level) async {}
  @override
  Future<void> setSpeakerLevel(double level) async {}

  @override
  Future<AudioDeviceState> getAudioDevices() async => const AudioDeviceState(
    devices: [],
    captureDeviceId: -1,
    playbackDeviceId: -1,
  );

  @override
  Future<void> setAudioDevices({
    required int captureDeviceId,
    required int playbackDeviceId,
  }) async {}

  @override
  Future<void> setRingtoneStyle(int style) async {}

  @override
  Future<void> setRingtoneFile(String path) async {}

  @override
  Future<void> dispose() async {}
}

void main() {
  final AsteraSipPlatform initialPlatform = AsteraSipPlatform.instance;

  test('$MethodChannelAsteraSip is the default instance', () {
    expect(initialPlatform, isInstanceOf<MethodChannelAsteraSip>());
  });

  test('register delegates a validated account', () async {
    final asteraSipPlugin = AsteraSip();
    final fakePlatform = MockAsteraSipPlatform();
    AsteraSipPlatform.instance = fakePlatform;
    const account = SipAccount(
      id: '1001',
      server: 'santral.astera.com.tr',
      port: 5060,
      transport: SipTransport.udp,
      username: '1001',
      password: 'secret',
      displayName: '1001',
    );

    await asteraSipPlugin.register(account);

    expect(fakePlatform.registeredAccount, same(account));
  });

  test('outgoing calls retain their selected account', () async {
    final asteraSipPlugin = AsteraSip();
    final fakePlatform = MockAsteraSipPlatform();
    AsteraSipPlatform.instance = fakePlatform;

    await asteraSipPlugin.makeCall('2002', accountId: 'account-b');

    expect(fakePlatform.outgoingAccountId, 'account-b');
    expect(fakePlatform.outgoingDestination, '2002');
  });

  test('native events retain account and call association', () {
    final registration = RegistrationEvent.fromChannel({
      'accountId': 'account-b',
      'state': 'registered',
      'statusCode': 200,
      'detail': 'OK',
    });
    final call = CallEvent.fromChannel({
      'accountId': 'account-b',
      'callId': '42',
      'state': 'incoming',
      'remoteUri': 'sip:2002@example.test',
      'statusCode': 0,
      'detail': 'Incoming',
    });

    expect(registration.accountId, 'account-b');
    expect(call.accountId, 'account-b');
    expect(call.callId, '42');
    expect(call.state, CallState.incoming);
  });
}
