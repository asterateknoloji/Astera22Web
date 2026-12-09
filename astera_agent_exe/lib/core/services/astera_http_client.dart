import 'dart:io';

HttpClient createAsteraHttpClient() {
  final client = HttpClient()..connectionTimeout = const Duration(seconds: 5);

  // PBX installations are frequently reached directly by IP while their TLS
  // certificate belongs to the public panel hostname. Accept that mismatch
  // only for literal IP targets; hostname connections keep full validation.
  client.badCertificateCallback = (_, host, _) {
    return InternetAddress.tryParse(host) != null;
  };
  return client;
}
