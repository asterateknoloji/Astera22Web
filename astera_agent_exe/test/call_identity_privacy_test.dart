import 'package:astera_softphone/presence/services/presence_service.dart';
import 'package:astera_softphone/core/privacy/phone_number_mask.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  test('privacy policy defaults are backward compatible', () {
    final policy = CallIdentityPrivacy.fromJson(const {});

    expect(policy.maskIncomingNumber, isFalse);
    expect(policy.maskOutgoingNumber, isFalse);
    expect(policy.showShortNumbers, isTrue);
  });

  test('privacy policy parses independent directions', () {
    final policy = CallIdentityPrivacy.fromJson(const {
      'mask_incoming_number': true,
      'mask_outgoing_number': false,
      'show_short_numbers': false,
    });

    expect(policy.masks('incoming'), isTrue);
    expect(policy.masks('outgoing'), isFalse);
    expect(policy.showShortNumbers, isFalse);
  });

  test('masks last four digits while preserving labels and formatting', () {
    expect(maskPhoneNumber('05321234567'), '0532123****');
    expect(maskPhoneNumber('+90 (532) 123-45-67'), '+90 (532) 123-**-**');
    expect(
      maskPhoneNumber('"Customer" <sip:905321234567@pbx>'),
      '"Customer" <sip:90532123****@pbx>',
    );
    expect(maskPhoneNumber('1001'), '1001');
    expect(maskPhoneNumber('12345'), '12345');
    expect(maskPhoneNumber('123456'), '123456');
    expect(maskPhoneNumber('1234567'), '1234567');
    expect(maskPhoneNumber('12345', showShortNumbers: false), '*****');
    expect(maskPhoneNumber('Bilinmiyor'), 'Bilinmiyor');
    expect(maskPhoneNumber('Agent 1001'), 'Agent 1001');
    expect(maskPhoneNumber(''), '');
  });
}
