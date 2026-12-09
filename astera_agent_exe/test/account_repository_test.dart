import 'dart:io';

import 'package:astera_sip/astera_sip.dart';
import 'package:astera_softphone/settings/services/account_repository.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  test('migrates a legacy root account without data loss', () {
    final accounts = AccountRepository.decodeAccounts({
      'server': 'pbx.example.test',
      'username': '1001',
      'authUsername': 'auth-1001',
      'displayName': 'Main line',
      'registrationInterval': 120,
    });

    expect(accounts, hasLength(1));
    expect(accounts.single.id, '1001');
    expect(accounts.single.accountName, 'Main line');
    expect(accounts.single.server, 'pbx.example.test');
    expect(accounts.single.authUsername, 'auth-1001');
    expect(accounts.single.registrationInterval, 120);
    expect(accounts.single.enabled, isTrue);
  });

  test('keeps multiple accounts and assigns stable unique ids', () {
    final accounts = AccountRepository.decodeAccounts({
      'accounts': [
        {
          'id': 'shared',
          'accountName': 'First',
          'server': 'one.example.test',
          'port': 5060,
          'transport': 'udp',
          'username': '1001',
          'maskIncomingNumber': true,
          'maskOutgoingNumber': false,
        },
        {
          'id': 'shared',
          'accountName': 'Second',
          'server': 'two.example.test',
          'port': 5060,
          'transport': 'udp',
          'username': '2002',
          'enabled': false,
        },
      ],
    });

    expect(accounts.map((account) => account.id), ['shared', '2002']);
    expect(accounts.first.maskIncomingNumber, isTrue);
    expect(accounts.first.maskOutgoingNumber, isFalse);
    expect(accounts.last.enabled, isFalse);
  });

  test('persists the local click-to-call port', () async {
    final directory = await Directory.systemTemp.createTemp(
      'astera-click-to-call-',
    );
    final file = File('${directory.path}${Platform.pathSeparator}config.json');
    try {
      final repository = AccountRepository(AsteraSip(), configFile: file);
      await repository.initialize();
      expect(repository.clickToCallPort, 6587);

      await repository.setClickToCallPort(7654);
      final reloaded = AccountRepository(AsteraSip(), configFile: file);
      await reloaded.initialize();
      expect(reloaded.clickToCallPort, 7654);
    } finally {
      await directory.delete(recursive: true);
    }
  });
}
