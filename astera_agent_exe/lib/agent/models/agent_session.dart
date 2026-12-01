class AgentSession {
  const AgentSession({
    required this.token,
    required this.agent,
    required this.sip,
    required this.snapshot,
  });

  final String token;
  final Map<String, dynamic> agent;
  final Map<String, dynamic> sip;
  final Map<String, dynamic> snapshot;

  String get displayName =>
      agent['display_name'] as String? ?? agent['username'] as String? ?? '';
  String get extension => agent['extension'] as String? ?? '';

  factory AgentSession.fromJson(Map<String, dynamic> json) => AgentSession(
    token: json['token'] as String,
    agent: Map<String, dynamic>.from(json['agent'] as Map),
    sip: Map<String, dynamic>.from(json['sip'] as Map),
    snapshot: Map<String, dynamic>.from(json['snapshot'] as Map),
  );
}
