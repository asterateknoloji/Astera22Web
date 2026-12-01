import 'package:astera_softphone/core/call/click_to_call.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  test('detects click-to-call agent leg by caller display name', () {
    expect(isClickToCallAgentLeg('Aranacak'), isTrue);
    expect(isClickToCallAgentLeg('  ARANACAK  '), isTrue);
    expect(isClickToCallAgentLeg(null), isFalse);
    expect(isClickToCallAgentLeg('Müşteri'), isFalse);
    expect(isClickToCallAgentLeg('905307711717'), isFalse);
  });
}