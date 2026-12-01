import 'package:astera_sip/astera_sip.dart';
import 'package:flutter/material.dart';

import '../core/models/app_config.dart';
import '../core/services/app_logger.dart';
import '../settings/models/sip_account_profile.dart';
import '../settings/services/account_repository.dart';
import '../sip/services/registration_controller.dart';
import 'models/agent_session.dart';
import 'services/agent_api_client.dart';
import 'services/agent_preferences.dart';
import 'ui/agent_login_screen.dart';
import 'ui/agent_workspace_screen.dart';

class AsteraAgentApp extends StatefulWidget {
  const AsteraAgentApp({required this.config, super.key});
  final AppConfig config;

  @override
  State<AsteraAgentApp> createState() => _AsteraAgentAppState();
}

class _AsteraAgentAppState extends State<AsteraAgentApp> {
  AgentApiClient? _api;
  AgentSession? _session;
  RegistrationController? _registration;
  AccountRepository? _repository;
  int _loginGeneration = 0;

  Future<void> _onLogin(
    AgentApiClient api,
    AgentSession session,
    AgentPreferences preferences,
  ) async {
    final sip = AsteraSip();
    final repository = AccountRepository(sip);
    await repository.initialize();
    for (final account in repository.accounts.toList()) {
      await repository.delete(account.id);
    }

    final sipData = session.sip;
    final serverFromUrl = Uri.parse(preferences.serverUrl).host;
    final transportName = sipData['transport'] as String? ?? 'udp';
    final transport = SipTransport.values.firstWhere(
      (item) => item.name == transportName,
      orElse: () => SipTransport.udp,
    );
    final profile = SipAccountProfile(
      id: 'agent-${session.agent['dept_id']}-${session.extension}',
      accountName: '${session.displayName} · ${session.extension}',
      server: serverFromUrl,
      port: (sipData['port'] as num?)?.toInt() ?? 5060,
      transport: transport,
      username: sipData['sip_username'] as String? ?? session.extension,
      authUsername: sipData['auth_username'] as String? ?? session.extension,
      domain: serverFromUrl,
      displayName: sipData['name'] as String? ?? session.displayName,
      registrationInterval:
          (sipData['registration_interval'] as num?)?.toInt() ?? 300,
      crmApiUrl: '${preferences.serverUrl}/api.php',
      presenceApiUrl: '${preferences.serverUrl}/webphone_status.php',
      maskIncomingNumber: sipData['mask_incoming_number'] as bool? ?? false,
      maskOutgoingNumber: sipData['mask_outgoing_number'] as bool? ?? false,
      showShortNumbers: sipData['show_short_numbers'] as bool? ?? true,
    );
    await repository.save(
      profile,
      password: sipData['sip_password'] as String? ?? '',
    );
    await repository.setActive(profile.id);

    final registration = RegistrationController(
      sip: sip,
      logger: AppLogger(),
      config: widget.config,
    );
    if (!mounted) {
      api.close();
      return;
    }
    setState(() {
      _api = api;
      _session = session;
      _registration = registration;
      _repository = repository;
    });
  }

  Future<void> _logout() async {
    final api = _api;
    if (mounted) {
      setState(() {
        _api = null;
        _session = null;
        _registration = null;
        _repository = null;
        _loginGeneration++;
      });
      // Give Flutter a chance to dispose the workspace and close its local
      // listener before the remote logout request is awaited.
      await Future<void>.delayed(Duration.zero);
    }
    try {
      await api?.logout();
    } catch (_) {
      // Yerel çıkış, sunucu bağlantısı kesilmiş olsa da tamamlanır.
    }
    api?.close();
  }

  @override
  Widget build(BuildContext context) {
    final colorScheme = ColorScheme.fromSeed(
      seedColor: const Color(0xFFF26A21),
      brightness: Brightness.light,
    );
    return MaterialApp(
      title: 'Astera Agent',
      debugShowCheckedModeBanner: false,
      theme: ThemeData(
        colorScheme: colorScheme,
        useMaterial3: true,
        fontFamily: 'Segoe UI',
        inputDecorationTheme: InputDecorationTheme(
          filled: true,
          fillColor: Colors.white,
          border: OutlineInputBorder(borderRadius: BorderRadius.circular(8)),
        ),
        cardTheme: const CardThemeData(
          color: Colors.white,
          margin: EdgeInsets.zero,
        ),
      ),
      home:
          _session == null ||
              _api == null ||
              _registration == null ||
              _repository == null
          ? AgentLoginScreen(
              key: ValueKey(_loginGeneration),
              defaultServerUrl: widget.config.apiBaseUrl,
              onLogin: _onLogin,
            )
          : AgentWorkspaceScreen(
              config: widget.config,
              api: _api!,
              session: _session!,
              registration: _registration!,
              repository: _repository!,
              onLogout: _logout,
            ),
    );
  }
}
