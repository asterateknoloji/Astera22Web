String maskPhoneNumber(String value, {bool showShortNumbers = true}) {
  if (!RegExp(r'\d').hasMatch(value)) return value;
  if (RegExp(r'\*').allMatches(value).length >= 4) return value;
  if (RegExp('sip:', caseSensitive: false).hasMatch(value)) {
    return value.replaceAllMapped(
      RegExp(r'sip:([^@;>\s]+)', caseSensitive: false),
      (match) =>
          'sip:${maskPhoneNumber(match.group(1) ?? '', showShortNumbers: showShortNumbers)}',
    );
  }
  if (!RegExp(r'^[+*#().\s-]*\d[0-9+*#().\s-]*$').hasMatch(value.trim())) {
    return value;
  }
  final digitCount = RegExp(r'\d').allMatches(value).length;
  if (digitCount <= 7 && showShortNumbers) return value;
  var remaining = digitCount <= 7 ? digitCount : digitCount.clamp(0, 4);
  final characters = value.split('');
  for (
    var index = characters.length - 1;
    index >= 0 && remaining > 0;
    index--
  ) {
    if (RegExp(r'\d').hasMatch(characters[index])) {
      characters[index] = '*';
      remaining--;
    }
  }
  return characters.join();
}
