/// Caller-ID display name on AMI click-to-call agent ring leg (must match PHP).
const clickToCallCallerNameMarker = 'aranacak';

bool isClickToCallAgentLeg(String? callerName) {
  return (callerName ?? '').trim().toLowerCase() == clickToCallCallerNameMarker;
}