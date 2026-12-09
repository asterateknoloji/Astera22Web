enum RegistrationState {
  initializing,
  registering,
  registered,
  registrationFailed,
  disconnected,
}

class RegistrationEvent {
  const RegistrationEvent({
    this.accountId = '',
    required this.state,
    required this.statusCode,
    required this.detail,
  });

  final String accountId;
  final RegistrationState state;
  final int statusCode;
  final String detail;

  factory RegistrationEvent.fromChannel(Object? value) {
    final map = Map<Object?, Object?>.from(value! as Map);
    final rawState = map['state'] as String? ?? 'disconnected';
    return RegistrationEvent(
      accountId: map['accountId'] as String? ?? '',
      state: switch (rawState) {
        'initializing' => RegistrationState.initializing,
        'registering' => RegistrationState.registering,
        'registered' => RegistrationState.registered,
        'registrationFailed' => RegistrationState.registrationFailed,
        _ => RegistrationState.disconnected,
      },
      statusCode: map['statusCode'] as int? ?? 0,
      detail: map['detail'] as String? ?? '',
    );
  }
}
