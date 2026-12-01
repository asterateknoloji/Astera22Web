import 'dart:convert';
import 'dart:io';
import 'dart:math';

class AgentPreferences {
  AgentPreferences({
    required this.serverUrl,
    required this.deptId,
    required this.username,
    required this.deviceId,
  });

  final String serverUrl;
  final String deptId;
  final String username;
  final String deviceId;

  static Future<AgentPreferences> load(String defaultServerUrl) async {
    final file = await _file();
    if (await file.exists()) {
      try {
        final root =
            jsonDecode(await file.readAsString()) as Map<String, dynamic>;
        return AgentPreferences(
          serverUrl: root['serverUrl'] as String? ?? defaultServerUrl,
          deptId: root['deptId'] as String? ?? '',
          username: root['username'] as String? ?? '',
          deviceId: root['deviceId'] as String? ?? _newDeviceId(),
        );
      } catch (_) {
        // Bozuk tercih dosyası güvenli varsayılanlarla yenilenir.
      }
    }
    final preferences = AgentPreferences(
      serverUrl: defaultServerUrl,
      deptId: '',
      username: '',
      deviceId: _newDeviceId(),
    );
    await preferences.save();
    return preferences;
  }

  Future<void> save() async {
    final file = await _file();
    await file.parent.create(recursive: true);
    await file.writeAsString(
      const JsonEncoder.withIndent('  ').convert({
        'version': 1,
        'serverUrl': serverUrl,
        'deptId': deptId,
        'username': username,
        'deviceId': deviceId,
      }),
      flush: true,
    );
  }

  static Future<File> _file() async {
    final localAppData = Platform.environment['LOCALAPPDATA'] ?? '.';
    return File(
      '$localAppData${Platform.pathSeparator}AsteraAgent'
      '${Platform.pathSeparator}config${Platform.pathSeparator}preferences.json',
    );
  }

  static String _newDeviceId() {
    final random = Random.secure();
    final bytes = List<int>.generate(24, (_) => random.nextInt(256));
    return base64UrlEncode(bytes).replaceAll('=', '');
  }
}
