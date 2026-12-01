import 'package:flutter/material.dart';

import '../../core/models/app_config.dart';
import '../../settings/services/account_repository.dart';
import '../../sip/services/registration_controller.dart';
import '../../ui/screens/accounts_screen.dart';
import '../models/agent_session.dart';
import '../services/agent_api_client.dart';
import 'agent_dashboard_screen.dart';

class AgentWorkspaceScreen extends StatelessWidget {
  const AgentWorkspaceScreen({
    required this.config,
    required this.api,
    required this.session,
    required this.registration,
    required this.repository,
    required this.onLogout,
    super.key,
  });

  final AppConfig config;
  final AgentApiClient api;
  final AgentSession session;
  final RegistrationController registration;
  final AccountRepository repository;
  final Future<void> Function() onLogout;

  @override
  Widget build(BuildContext context) => AgentDashboardScreen(
    api: api,
    session: session,
    onLogout: () async {
      await registration.shutdown();
      await onLogout();
    },
    softphone: AccountsScreen(
      config: config,
      registration: registration,
      repository: repository,
      agentMode: true,
      dashboardMode: true,
      agentLabel: session.extension,
    ),
  );
}
