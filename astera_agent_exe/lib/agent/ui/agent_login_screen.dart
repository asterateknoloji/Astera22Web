import 'dart:async';

import 'package:flutter/material.dart';

import '../models/agent_session.dart';
import '../services/agent_api_client.dart';
import '../services/agent_preferences.dart';

typedef AgentLoginCallback =
    Future<void> Function(
      AgentApiClient api,
      AgentSession session,
      AgentPreferences preferences,
    );

class AgentLoginScreen extends StatefulWidget {
  const AgentLoginScreen({
    required this.defaultServerUrl,
    required this.onLogin,
    super.key,
  });

  final String defaultServerUrl;
  final AgentLoginCallback onLogin;

  @override
  State<AgentLoginScreen> createState() => _AgentLoginScreenState();
}

class _AgentLoginScreenState extends State<AgentLoginScreen> {
  final _formKey = GlobalKey<FormState>();
  final _password = TextEditingController();
  final _server = TextEditingController();
  AgentPreferences? _preferences;
  AgentApiClient? _api;
  List<Map<String, dynamic>> _departments = const [];
  List<Map<String, dynamic>> _agents = const [];
  String _deptId = '';
  String _username = '';
  bool _loading = true;
  bool _submitting = false;
  bool _showServer = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    unawaited(_initialize());
  }

  Future<void> _initialize() async {
    try {
      final preferences = await AgentPreferences.load(widget.defaultServerUrl);
      _preferences = preferences;
      _server.text = preferences.serverUrl;
      await _connect(
        preferredDept: preferences.deptId,
        preferredUsername: preferences.username,
      );
    } catch (error) {
      _error = error.toString();
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _connect({
    String preferredDept = '',
    String preferredUsername = '',
  }) async {
    final nextApi = AgentApiClient(baseUrl: _server.text);
    final departments = await nextApi.departments();
    _api?.close();
    _api = nextApi;
    _departments = departments;
    _deptId = departments.any((item) => item['id'] == preferredDept)
        ? preferredDept
        : '';
    _username = '';
    _agents = const [];
    if (_deptId.isNotEmpty) {
      await _loadAgents(preferredUsername: preferredUsername);
    }
  }

  Future<void> _loadAgents({String preferredUsername = ''}) async {
    if (_deptId.isEmpty || _api == null) {
      _agents = const [];
      _username = '';
      return;
    }
    final agents = await _api!.agents(_deptId);
    _agents = agents;
    _username = agents.any((item) => item['username'] == preferredUsername)
        ? preferredUsername
        : '';
  }

  Future<void> _changeServer() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      await _connect();
      _showServer = false;
    } catch (error) {
      _error = error.toString();
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _login() async {
    if (!_formKey.currentState!.validate() || _api == null || _preferences == null) {
      return;
    }
    setState(() {
      _submitting = true;
      _error = null;
    });
    try {
      final preferences = AgentPreferences(
        serverUrl: _server.text.trim(),
        deptId: _deptId,
        username: _username,
        deviceId: _preferences!.deviceId,
      );
      await preferences.save();
      final session = await _api!.login(
        deptId: _deptId,
        username: _username,
        password: _password.text,
        deviceId: preferences.deviceId,
      );
      _password.clear();
      final authenticatedApi = _api!;
      _api = null;
      await widget.onLogin(authenticatedApi, session, preferences);
    } catch (error) {
      _password.clear();
      _error = error.toString();
    } finally {
      if (mounted) setState(() => _submitting = false);
    }
  }

  @override
  void dispose() {
    _api?.close();
    _password.dispose();
    _server.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: const Color(0xFF17243A),
      body: Center(
        child: SingleChildScrollView(
          padding: const EdgeInsets.all(24),
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 430),
            child: Card(
              elevation: 12,
              child: Padding(
                padding: const EdgeInsets.all(28),
                child: Form(
                  key: _formKey,
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      const _AgentBrand(),
                      const SizedBox(height: 28),
                      if (_loading)
                        const Center(child: CircularProgressIndicator())
                      else ...[
                        DropdownButtonFormField<String>(
                          initialValue: _deptId.isEmpty ? null : _deptId,
                          decoration: const InputDecoration(
                            labelText: 'Firma / Departman',
                            prefixIcon: Icon(Icons.business_outlined),
                          ),
                          items: _departments
                              .map(
                                (item) => DropdownMenuItem(
                                  value: item['id'] as String,
                                  child: Text(item['name'] as String),
                                ),
                              )
                              .toList(),
                          onChanged: _submitting
                              ? null
                              : (value) async {
                                  setState(() {
                                    _deptId = value ?? '';
                                    _username = '';
                                    _agents = const [];
                                  });
                                  try {
                                    await _loadAgents();
                                  } catch (error) {
                                    _error = error.toString();
                                  }
                                  if (mounted) setState(() {});
                                },
                          validator: (value) =>
                              value == null || value.isEmpty ? 'Firma seçin' : null,
                        ),
                        const SizedBox(height: 14),
                        DropdownButtonFormField<String>(
                          key: ValueKey('$_deptId:$_username:${_agents.length}'),
                          initialValue: _username.isEmpty ? null : _username,
                          decoration: const InputDecoration(
                            labelText: 'Agent ID / Dahili',
                            prefixIcon: Icon(Icons.support_agent),
                          ),
                          items: _agents
                              .map(
                                (item) => DropdownMenuItem(
                                  value: item['username'] as String,
                                  child: Text(
                                    '${item['display_name']} · ${item['extension']}',
                                  ),
                                ),
                              )
                              .toList(),
                          onChanged: _submitting
                              ? null
                              : (value) => setState(() => _username = value ?? ''),
                          validator: (value) =>
                              value == null || value.isEmpty ? 'Agent seçin' : null,
                        ),
                        const SizedBox(height: 14),
                        TextFormField(
                          controller: _password,
                          obscureText: true,
                          autofocus: _deptId.isNotEmpty && _username.isNotEmpty,
                          autofillHints: const [],
                          decoration: const InputDecoration(
                            labelText: 'Şifre',
                            prefixIcon: Icon(Icons.lock_outline),
                          ),
                          validator: (value) =>
                              value == null || value.isEmpty ? 'Şifre gerekli' : null,
                          onFieldSubmitted: (_) => _login(),
                        ),
                        const SizedBox(height: 12),
                        const ListTile(
                          dense: true,
                          contentPadding: EdgeInsets.zero,
                          leading: Icon(Icons.phone_in_talk_outlined),
                          title: Text('Telefon: Astera Agent Softphone'),
                          subtitle: Text(
                            'Dahili ve SIP ayarları girişten sonra otomatik alınır.',
                          ),
                        ),
                        if (_error != null) ...[
                          const SizedBox(height: 8),
                          Text(
                            _error!,
                            textAlign: TextAlign.center,
                            style: const TextStyle(color: Colors.red),
                          ),
                        ],
                        const SizedBox(height: 16),
                        FilledButton.icon(
                          onPressed: _submitting ? null : _login,
                          icon: _submitting
                              ? const SizedBox.square(
                                  dimension: 18,
                                  child: CircularProgressIndicator(strokeWidth: 2),
                                )
                              : const Icon(Icons.login),
                          label: Text(
                            _submitting ? 'Giriş yapılıyor…' : 'Giriş Yap',
                          ),
                        ),
                        TextButton.icon(
                          onPressed: _submitting
                              ? null
                              : () => setState(() => _showServer = !_showServer),
                          icon: const Icon(Icons.settings_ethernet, size: 17),
                          label: const Text('Santral bağlantısı'),
                        ),
                        if (_showServer)
                          Row(
                            children: [
                              Expanded(
                                child: TextFormField(
                                  controller: _server,
                                  decoration: const InputDecoration(
                                    labelText: 'HTTPS santral adresi',
                                    hintText: 'https://192.168.181.74',
                                  ),
                                ),
                              ),
                              const SizedBox(width: 8),
                              IconButton.filled(
                                tooltip: 'Bağlan',
                                onPressed: _changeServer,
                                icon: const Icon(Icons.sync),
                              ),
                            ],
                          ),
                      ],
                    ],
                  ),
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }
}

class _AgentBrand extends StatelessWidget {
  const _AgentBrand();

  @override
  Widget build(BuildContext context) => const Column(
    children: [
      CircleAvatar(
        radius: 24,
        backgroundColor: Color(0xFFF26A21),
        child: Text(
          'A',
          style: TextStyle(
            color: Colors.white,
            fontSize: 24,
            fontWeight: FontWeight.w800,
          ),
        ),
      ),
      SizedBox(height: 12),
      Text(
        'A S T E R A',
        style: TextStyle(
          fontSize: 23,
          fontWeight: FontWeight.w800,
          letterSpacing: 2,
        ),
      ),
      SizedBox(height: 5),
      Text('Çağrı merkezi Agent uygulaması'),
    ],
  );
}
