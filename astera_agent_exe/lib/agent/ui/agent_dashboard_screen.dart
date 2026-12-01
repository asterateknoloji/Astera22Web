import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:flutter/material.dart';

import '../models/agent_session.dart';
import '../services/agent_api_client.dart';

class AgentDashboardScreen extends StatefulWidget {
  const AgentDashboardScreen({
    required this.api,
    required this.session,
    required this.softphone,
    required this.onLogout,
    super.key,
  });

  final AgentApiClient api;
  final AgentSession session;
  final Widget softphone;
  final Future<void> Function() onLogout;

  @override
  State<AgentDashboardScreen> createState() => _AgentDashboardScreenState();
}

class _AgentDashboardScreenState extends State<AgentDashboardScreen> {
  late Map<String, dynamic> _snapshot;
  Timer? _refreshTimer;
  bool _busy = false;
  String? _error;
  List<String> _queueOrder = const [];

  @override
  void initState() {
    super.initState();
    _snapshot = widget.session.snapshot;
    unawaited(_loadQueueOrder());
    _refreshTimer = Timer.periodic(
      const Duration(seconds: 3),
      (_) => unawaited(_refresh()),
    );
  }

  String get _layoutKey =>
      '${widget.session.agent['dept_id'] ?? ''}:${widget.session.agent['username'] ?? widget.session.extension}';

  Future<void> _loadQueueOrder() async {
    final order = await _QueueLayoutStore.load(_layoutKey);
    if (mounted) setState(() => _queueOrder = order);
  }

  Future<void> _saveQueueOrder() =>
      _QueueLayoutStore.save(_layoutKey, _queueOrder);

  Future<void> _logout() async {
    await _saveQueueOrder();
    await widget.onLogout();
  }

  List<Map<String, dynamic>> _orderedQueues(Object? value) {
    final queues = _maps(value);
    final positions = {
      for (var index = 0; index < _queueOrder.length; index++)
        _queueOrder[index]: index,
    };
    queues.sort((left, right) {
      final leftId = '${left['id']}';
      final rightId = '${right['id']}';
      return (positions[leftId] ?? 100000).compareTo(
        positions[rightId] ?? 100000,
      );
    });
    return queues;
  }

  void _reorderQueues(int oldIndex, int newIndex) {
    final queues = _orderedQueues(_snapshot['queues']);
    final moved = queues.removeAt(oldIndex);
    queues.insert(newIndex, moved);
    setState(
      () => _queueOrder = queues.map((queue) => '${queue['id']}').toList(),
    );
    unawaited(_saveQueueOrder());
  }

  @override
  void dispose() {
    _refreshTimer?.cancel();
    super.dispose();
  }

  Future<void> _refresh() async {
    if (_busy) return;
    try {
      final value = await widget.api.snapshot();
      if (!mounted) return;
      setState(() {
        _snapshot = value;
        _error = null;
      });
    } on AgentApiException catch (error) {
      if (error.statusCode == 401) {
        await _logout();
      } else if (mounted) {
        setState(() => _error = error.message);
      }
    } catch (error) {
      if (mounted) setState(() => _error = '$error');
    }
  }

  Future<void> _setBreak(int? breakTypeId) async {
    if (_busy) return;
    setState(() => _busy = true);
    try {
      final value = breakTypeId == null
          ? await widget.api.endBreak()
          : await widget.api.startBreak(breakTypeId);
      if (!mounted) return;
      setState(() {
        _snapshot = value;
        _error = null;
      });
    } catch (error) {
      if (mounted) setState(() => _error = '$error');
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final queues = _orderedQueues(_snapshot['queues']);
    final waiting = _maps(_snapshot['waiting_calls']);
    final recent = _maps(_snapshot['recent_calls']);
    final stats = _map(_snapshot['stats']);
    final activeBreak = _snapshot['active_break'] is Map
        ? _map(_snapshot['active_break'])
        : null;
    final extensionState = _map(_snapshot['extension_status']);

    return Scaffold(
      backgroundColor: const Color(0xFFF2F5F9),
      body: SafeArea(
        child: Column(
          children: [
            _Header(
              session: widget.session,
              state: extensionState,
              activeBreak: activeBreak,
              busy: _busy,
              onRefresh: _refresh,
              onLogout: _logout,
            ),
            if (_error != null)
              MaterialBanner(
                content: Text(_error!),
                leading: const Icon(Icons.error_outline, color: Colors.red),
                actions: [
                  TextButton(
                    onPressed: () => setState(() => _error = null),
                    child: const Text('Kapat'),
                  ),
                ],
              ),
            Expanded(
              child: LayoutBuilder(
                builder: (context, constraints) {
                  if (constraints.maxWidth < 900) {
                    return ListView(
                      padding: const EdgeInsets.all(8),
                      children: [
                        SizedBox(
                          height: 430,
                          child: _QueuePanel(
                            queues: queues,
                            onReorder: _reorderQueues,
                          ),
                        ),
                        const SizedBox(height: 8),
                        SizedBox(height: 440, child: widget.softphone),
                        const SizedBox(height: 8),
                        SizedBox(
                          height: 230,
                          child: _WaitingPanel(calls: waiting),
                        ),
                        const SizedBox(height: 8),
                        _BreakPanel(
                          stats: stats,
                          activeBreak: activeBreak,
                          breakTypes: _maps(_snapshot['break_types']),
                          busy: _busy,
                          onBreak: _setBreak,
                        ),
                        const SizedBox(height: 8),
                        _HistoryPanel(stats: stats, calls: recent),
                      ],
                    );
                  }
                  return Padding(
                    padding: const EdgeInsets.all(5),
                    child: Column(
                      children: [
                        Expanded(
                          child: Row(
                            crossAxisAlignment: CrossAxisAlignment.stretch,
                            children: [
                              Expanded(
                                flex: 29,
                                child: _QueuePanel(
                                  queues: queues,
                                  onReorder: _reorderQueues,
                                ),
                              ),
                              const SizedBox(width: 5),
                              Expanded(flex: 42, child: widget.softphone),
                              const SizedBox(width: 5),
                              Expanded(
                                flex: 29,
                                child: Column(
                                  children: [
                                    Expanded(
                                      child: _WaitingPanel(calls: waiting),
                                    ),
                                    const SizedBox(height: 5),
                                    Expanded(
                                      child: _BreakPanel(
                                        stats: stats,
                                        activeBreak: activeBreak,
                                        breakTypes: _maps(
                                          _snapshot['break_types'],
                                        ),
                                        busy: _busy,
                                        onBreak: _setBreak,
                                      ),
                                    ),
                                  ],
                                ),
                              ),
                            ],
                          ),
                        ),
                        const SizedBox(height: 5),
                        SizedBox(
                          height: constraints.maxHeight.clamp(190, 235) * .86,
                          child: _HistoryPanel(stats: stats, calls: recent),
                        ),
                      ],
                    ),
                  );
                },
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _Header extends StatelessWidget {
  const _Header({
    required this.session,
    required this.state,
    required this.activeBreak,
    required this.busy,
    required this.onRefresh,
    required this.onLogout,
  });

  final AgentSession session;
  final Map<String, dynamic> state;
  final Map<String, dynamic>? activeBreak;
  final bool busy;
  final VoidCallback onRefresh;
  final Future<void> Function() onLogout;

  @override
  Widget build(BuildContext context) {
    final available = activeBreak == null;
    return Container(
      height: 49,
      color: const Color(0xFF101C32),
      padding: const EdgeInsets.symmetric(horizontal: 10),
      child: Row(
        children: [
          Container(
            width: 27,
            height: 27,
            alignment: Alignment.center,
            decoration: BoxDecoration(
              color: const Color(0xFFE37C24),
              borderRadius: BorderRadius.circular(7),
            ),
            child: const Text(
              'A',
              style: TextStyle(
                color: Colors.white,
                fontWeight: FontWeight.w900,
              ),
            ),
          ),
          const SizedBox(width: 8),
          const Column(
            mainAxisAlignment: MainAxisAlignment.center,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(
                'ASTERA',
                style: TextStyle(
                  color: Colors.white,
                  fontSize: 13,
                  fontWeight: FontWeight.w900,
                  letterSpacing: 1.5,
                ),
              ),
              Text(
                'Agent paneli',
                style: TextStyle(color: Color(0xFF9EAAC0), fontSize: 9),
              ),
            ],
          ),
          const SizedBox(width: 12),
          _HeaderPill(
            'Agent ID: ${session.agent['agent_id'] ?? session.agent['username']} · '
            '${session.extension} · Softphone · Sürüm 1.0.4',
          ),
          const Spacer(),
          IconButton(
            tooltip: 'Yenile',
            onPressed: busy ? null : onRefresh,
            color: Colors.white70,
            icon: const Icon(Icons.refresh, size: 19),
          ),
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 6),
            decoration: BoxDecoration(
              color: available
                  ? const Color(0xFFE8F8EF)
                  : const Color(0xFFFFF2D9),
              borderRadius: BorderRadius.circular(20),
            ),
            child: Text(
              available
                  ? '${state['label'] ?? 'Müsait'}'
                  : '${activeBreak!['name']}',
              style: TextStyle(
                color: available
                    ? const Color(0xFF238653)
                    : const Color(0xFFB36A00),
                fontSize: 11,
                fontWeight: FontWeight.w700,
              ),
            ),
          ),
          const SizedBox(width: 7),
          TextButton.icon(
            onPressed: busy ? null : onLogout,
            style: TextButton.styleFrom(foregroundColor: Colors.white),
            icon: const Icon(Icons.logout, size: 17),
            label: const Text('Çıkış'),
          ),
        ],
      ),
    );
  }
}

class _HeaderPill extends StatelessWidget {
  const _HeaderPill(this.text);
  final String text;

  @override
  Widget build(BuildContext context) => Container(
    padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 5),
    decoration: BoxDecoration(
      color: const Color(0xFF1C2942),
      borderRadius: BorderRadius.circular(15),
    ),
    child: Text(
      text,
      style: const TextStyle(
        color: Color(0xFFD5DCE8),
        fontSize: 10,
        fontWeight: FontWeight.w600,
      ),
    ),
  );
}

class _Panel extends StatelessWidget {
  const _Panel({required this.title, required this.icon, required this.child});
  final String title;
  final IconData icon;
  final Widget child;

  @override
  Widget build(BuildContext context) => Container(
    clipBehavior: Clip.antiAlias,
    decoration: BoxDecoration(
      color: Colors.white,
      border: Border.all(color: const Color(0xFFDCE2EB)),
      borderRadius: BorderRadius.circular(7),
    ),
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Container(
          height: 35,
          padding: const EdgeInsets.symmetric(horizontal: 10),
          decoration: const BoxDecoration(
            border: Border(bottom: BorderSide(color: Color(0xFFE5E9F0))),
          ),
          child: Row(
            children: [
              Icon(icon, size: 16, color: const Color(0xFF69778C)),
              const SizedBox(width: 7),
              Text(
                title,
                style: const TextStyle(
                  color: Color(0xFF25324A),
                  fontSize: 12,
                  fontWeight: FontWeight.w700,
                ),
              ),
            ],
          ),
        ),
        Expanded(child: child),
      ],
    ),
  );
}

class _QueuePanel extends StatelessWidget {
  const _QueuePanel({required this.queues, required this.onReorder});
  final List<Map<String, dynamic>> queues;
  final void Function(int oldIndex, int newIndex) onReorder;

  @override
  Widget build(BuildContext context) => _Panel(
    title: 'Kuyruk Durumları',
    icon: Icons.format_list_bulleted,
    child: queues.isEmpty
        ? const _Empty('Atanmış kuyruk bulunamadı')
        : ReorderableListView.builder(
            buildDefaultDragHandles: false,
            padding: const EdgeInsets.all(7),
            itemCount: queues.length,
            itemBuilder: (context, index) {
              final queue = queues[index];
              final members = _maps(queue['members']);
              return Container(
                key: ValueKey('${queue['id']}'),
                margin: const EdgeInsets.only(bottom: 5),
                decoration: BoxDecoration(
                  color: const Color(0xFFFAFBFD),
                  border: Border.all(color: const Color(0xFFE0E5EC)),
                  borderRadius: BorderRadius.circular(6),
                ),
                child: ExpansionTile(
                  tilePadding: const EdgeInsets.fromLTRB(8, 0, 4, 0),
                  childrenPadding: const EdgeInsets.fromLTRB(7, 0, 7, 6),
                  minTileHeight: 40,
                  dense: true,
                  shape: const Border(),
                  collapsedShape: const Border(),
                  leading: ReorderableDragStartListener(
                    index: index,
                    child: const MouseRegion(
                      cursor: SystemMouseCursors.grab,
                      child: Icon(
                        Icons.drag_indicator,
                        size: 17,
                        color: Color(0xFF8793A5),
                      ),
                    ),
                  ),
                  title: Text(
                    '${queue['id']} · ${queue['name']}',
                    overflow: TextOverflow.ellipsis,
                    style: const TextStyle(
                      color: Color(0xFF344057),
                      fontSize: 10,
                      fontWeight: FontWeight.w700,
                    ),
                  ),
                  subtitle: Row(
                    children: [
                      _CompactMetric('M', queue['available'], Colors.green),
                      _CompactMetric('Mola', queue['paused'], Colors.orange),
                      _CompactMetric(
                        'Cvp',
                        queue['answered_today'],
                        Colors.blue,
                      ),
                      _CompactMetric(
                        'Kaçan',
                        queue['abandoned_today'] ?? queue['missed_today'],
                        Colors.red,
                      ),
                    ],
                  ),
                  children: [
                    if (members.isEmpty)
                      const Padding(
                        padding: EdgeInsets.all(6),
                        child: Text(
                          'Agent bulunamadı',
                          style: TextStyle(
                            color: Color(0xFF8B96A8),
                            fontSize: 9,
                          ),
                        ),
                      )
                    else
                      ...members.map(
                        (member) => Container(
                          margin: const EdgeInsets.only(top: 2),
                          padding: const EdgeInsets.symmetric(
                            horizontal: 6,
                            vertical: 4,
                          ),
                          decoration: BoxDecoration(
                            color: Colors.white,
                            borderRadius: BorderRadius.circular(5),
                          ),
                          child: Row(
                            children: [
                              Container(
                                width: 6,
                                height: 6,
                                decoration: BoxDecoration(
                                  color: _stateColor('${member['state']}'),
                                  shape: BoxShape.circle,
                                ),
                              ),
                              const SizedBox(width: 6),
                              Expanded(
                                child: Column(
                                  crossAxisAlignment: CrossAxisAlignment.start,
                                  children: [
                                    Text(
                                      '${member['name'] ?? member['extension']}',
                                      style: const TextStyle(fontSize: 8),
                                    ),
                                    Text(
                                      '${member['extension'] ?? ''}',
                                      style: const TextStyle(
                                        fontSize: 7,
                                        color: Color(0xFF8A95A7),
                                      ),
                                    ),
                                  ],
                                ),
                              ),
                              Column(
                                crossAxisAlignment: CrossAxisAlignment.end,
                                children: [
                                  Text(
                                    '${member['label'] ?? 'Bilinmiyor'}',
                                    style: TextStyle(
                                      color: _stateColor('${member['state']}'),
                                      fontSize: 8,
                                      fontWeight: FontWeight.w700,
                                    ),
                                  ),
                                  if (member['state'] == 'ringing' &&
                                      '${member['peer'] ?? ''}'.isNotEmpty)
                                    Text(
                                      '${member['peer']}',
                                      style: const TextStyle(
                                        color: Color(0xFF315E9E),
                                        fontSize: 8,
                                        fontWeight: FontWeight.w700,
                                      ),
                                    ),
                                ],
                              ),
                            ],
                          ),
                        ),
                      ),
                  ],
                ),
              );
            },
            onReorderItem: onReorder,
          ),
  );
}

class _CompactMetric extends StatelessWidget {
  const _CompactMetric(this.label, this.value, this.color);
  final String label;
  final Object? value;
  final Color color;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.only(right: 7, top: 2),
    child: Text(
      '$label ${value ?? 0}',
      style: TextStyle(fontSize: 7, color: color, fontWeight: FontWeight.w700),
    ),
  );
}

class _WaitingPanel extends StatelessWidget {
  const _WaitingPanel({required this.calls});
  final List<Map<String, dynamic>> calls;

  @override
  Widget build(BuildContext context) => _Panel(
    title: 'Bekleyen Çağrılar',
    icon: Icons.phone_in_talk_outlined,
    child: calls.isEmpty
        ? const _Empty('Bekleyen çağrı yok')
        : ListView.separated(
            padding: const EdgeInsets.all(8),
            itemCount: calls.length,
            separatorBuilder: (_, _) => const Divider(height: 1),
            itemBuilder: (_, index) {
              final call = calls[index];
              final callKey =
                  call['call_id'] ??
                  call['uniqueid'] ??
                  '${call['queue'] ?? call['queue_id']}|${call['caller']}|${call['entered_at'] ?? call['start_time'] ?? index}';
              return KeyedSubtree(
                key: ValueKey('$callKey'),
                child: ListTile(
                  dense: true,
                  contentPadding: const EdgeInsets.symmetric(horizontal: 5),
                  leading: CircleAvatar(
                    radius: 14,
                    child: Text('${call['position'] ?? index + 1}'),
                  ),
                  title: Text('${call['caller'] ?? 'Bilinmiyor'}'),
                  subtitle: Text(
                    '${call['queue_name'] ?? call['queue'] ?? ''}',
                  ),
                  trailing: _LiveDuration(
                    initialSeconds:
                        (call['wait_seconds'] as num?)?.toInt() ?? 0,
                    running: true,
                    color: Colors.red,
                    fontSize: 11,
                  ),
                ),
              );
            },
          ),
  );
}

class _BreakPanel extends StatelessWidget {
  const _BreakPanel({
    required this.stats,
    required this.activeBreak,
    required this.breakTypes,
    required this.busy,
    required this.onBreak,
  });

  final Map<String, dynamic> stats;
  final Map<String, dynamic>? activeBreak;
  final List<Map<String, dynamic>> breakTypes;
  final bool busy;
  final ValueChanged<int?> onBreak;

  @override
  Widget build(BuildContext context) => _Panel(
    title: 'Mola Yönetimi',
    icon: Icons.coffee_outlined,
    child: Padding(
      padding: const EdgeInsets.all(8),
      child: Column(
        children: [
          Row(
            children: [
              _TimeCard(
                label: 'Login Süresi',
                seconds: (stats['login_seconds'] as num?)?.toInt() ?? 0,
                running: true,
              ),
              const SizedBox(width: 6),
              _TimeCard(
                label: 'Bugün Mola',
                seconds: (stats['break_seconds'] as num?)?.toInt() ?? 0,
                running: activeBreak != null,
                orange: true,
              ),
            ],
          ),
          const SizedBox(height: 8),
          if (activeBreak != null)
            SizedBox(
              width: double.infinity,
              child: FilledButton.icon(
                onPressed: busy ? null : () => onBreak(null),
                icon: const Icon(Icons.play_arrow, size: 17),
                label: Text('${activeBreak!['name']} · Molayı Bitir'),
              ),
            )
          else
            Expanded(
              child: SingleChildScrollView(
                child: Wrap(
                  spacing: 5,
                  runSpacing: 5,
                  children: breakTypes
                      .map(
                        (item) => OutlinedButton.icon(
                          onPressed: busy
                              ? null
                              : () => onBreak(
                                  (item['break_type_id'] as num).toInt(),
                                ),
                          style: OutlinedButton.styleFrom(
                            minimumSize: const Size(115, 34),
                            textStyle: const TextStyle(fontSize: 10),
                          ),
                          icon: const Icon(Icons.coffee_outlined, size: 14),
                          label: Text('${item['name']}'),
                        ),
                      )
                      .toList(),
                ),
              ),
            ),
        ],
      ),
    ),
  );
}

class _TimeCard extends StatelessWidget {
  const _TimeCard({
    required this.label,
    required this.seconds,
    required this.running,
    this.orange = false,
  });
  final String label;
  final int seconds;
  final bool running;
  final bool orange;

  @override
  Widget build(BuildContext context) => Expanded(
    child: Container(
      padding: const EdgeInsets.symmetric(vertical: 8),
      decoration: BoxDecoration(
        color: orange ? const Color(0xFFFFF7E7) : const Color(0xFFF7F9FC),
        border: Border.all(
          color: orange ? const Color(0xFFF2D59C) : const Color(0xFFE1E6ED),
        ),
        borderRadius: BorderRadius.circular(6),
      ),
      child: Column(
        children: [
          Text(label, style: const TextStyle(fontSize: 9)),
          const SizedBox(height: 3),
          _LiveDuration(
            initialSeconds: seconds,
            running: running,
            color: orange ? const Color(0xFFC77812) : const Color(0xFF26344C),
          ),
        ],
      ),
    ),
  );
}

class _LiveDuration extends StatefulWidget {
  const _LiveDuration({
    required this.initialSeconds,
    required this.running,
    required this.color,
    this.fontSize = 13,
  });

  final int initialSeconds;
  final bool running;
  final Color color;
  final double fontSize;

  @override
  State<_LiveDuration> createState() => _LiveDurationState();
}

class _LiveDurationState extends State<_LiveDuration> {
  late int _seconds;
  Timer? _timer;

  @override
  void initState() {
    super.initState();
    _seconds = widget.initialSeconds;
    _scheduleNext();
  }

  @override
  void didUpdateWidget(covariant _LiveDuration oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.running == widget.running) return;
    _timer?.cancel();
    _seconds = widget.initialSeconds;
    _scheduleNext();
  }

  void _scheduleNext() {
    if (!widget.running) return;
    _timer = Timer(const Duration(seconds: 1), () {
      if (!mounted) return;
      setState(() => _seconds++);
      _scheduleNext();
    });
  }

  @override
  void dispose() {
    _timer?.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => Text(
    _duration(_seconds),
    style: TextStyle(
      fontSize: widget.fontSize,
      fontWeight: FontWeight.w800,
      color: widget.color,
    ),
  );
}

class _HistoryPanel extends StatelessWidget {
  const _HistoryPanel({required this.stats, required this.calls});
  final Map<String, dynamic> stats;
  final List<Map<String, dynamic>> calls;

  @override
  Widget build(BuildContext context) => Container(
    decoration: BoxDecoration(
      color: Colors.white,
      border: Border.all(color: const Color(0xFFDCE2EB)),
      borderRadius: BorderRadius.circular(7),
    ),
    child: Column(
      children: [
        SizedBox(
          height: 35,
          child: Row(
            children: [
              const SizedBox(width: 9),
              const Icon(
                Icons.insert_chart_outlined,
                size: 16,
                color: Color(0xFF62738D),
              ),
              const SizedBox(width: 7),
              const Text(
                'Günlük İstatistikler',
                style: TextStyle(fontSize: 11, fontWeight: FontWeight.w700),
              ),
              const SizedBox(width: 12),
              _StatChip('Toplam', stats['total']),
              _StatChip('Gelen', stats['incoming']),
              _StatChip('Gelen Cvps', stats['incoming_answered']),
              _StatChip('Giden', stats['outgoing']),
              _StatChip('Giden Cvps', stats['outgoing_answered']),
            ],
          ),
        ),
        const Divider(height: 1),
        const Padding(
          padding: EdgeInsets.fromLTRB(10, 5, 10, 3),
          child: Align(
            alignment: Alignment.centerLeft,
            child: Text(
              'Son 10 Çağrı',
              style: TextStyle(fontSize: 9, fontWeight: FontWeight.w700),
            ),
          ),
        ),
        Expanded(
          child: calls.isEmpty
              ? const _Empty('Henüz çağrı yok')
              : ListView.builder(
                  itemCount: calls.length,
                  itemBuilder: (_, index) {
                    final call = calls[index];
                    final outgoing = call['direction'] == 'outgoing';
                    return Container(
                      height: 25,
                      color: index.isOdd
                          ? const Color(0xFFFAFBFD)
                          : Colors.white,
                      padding: const EdgeInsets.symmetric(horizontal: 10),
                      child: Row(
                        children: [
                          Expanded(
                            flex: 22,
                            child: Text(
                              '${call['calldate'] ?? ''}',
                              style: const TextStyle(fontSize: 9),
                            ),
                          ),
                          Expanded(
                            flex: 22,
                            child: Text(
                              '${outgoing ? call['dst'] : call['src']}',
                              style: const TextStyle(fontSize: 9),
                            ),
                          ),
                          Expanded(
                            flex: 12,
                            child: Text(
                              outgoing ? 'Giden' : 'Gelen',
                              style: TextStyle(
                                fontSize: 9,
                                color: outgoing ? Colors.blue : Colors.green,
                                fontWeight: FontWeight.w700,
                              ),
                            ),
                          ),
                          Expanded(
                            flex: 12,
                            child: Text(
                              _duration(call['billsec'] ?? call['duration']),
                              style: const TextStyle(fontSize: 9),
                            ),
                          ),
                          Expanded(
                            flex: 16,
                            child: Text(
                              '${call['disposition'] ?? ''}',
                              style: const TextStyle(fontSize: 9),
                            ),
                          ),
                          Expanded(
                            flex: 16,
                            child: Text(
                              '${call['call_id'] ?? ''}',
                              overflow: TextOverflow.ellipsis,
                              style: const TextStyle(fontSize: 9),
                            ),
                          ),
                        ],
                      ),
                    );
                  },
                ),
        ),
      ],
    ),
  );
}

class _StatChip extends StatelessWidget {
  const _StatChip(this.label, this.value);
  final String label;
  final Object? value;

  @override
  Widget build(BuildContext context) => Container(
    margin: const EdgeInsets.only(right: 5),
    padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 4),
    decoration: BoxDecoration(
      color: const Color(0xFFF5F7FA),
      border: Border.all(color: const Color(0xFFE1E5EB)),
      borderRadius: BorderRadius.circular(14),
    ),
    child: Text(
      '$label: ${value ?? 0}',
      style: const TextStyle(fontSize: 9, color: Color(0xFF59677C)),
    ),
  );
}

class _Empty extends StatelessWidget {
  const _Empty(this.text);
  final String text;

  @override
  Widget build(BuildContext context) => Center(
    child: Text(
      text,
      style: const TextStyle(color: Color(0xFF8B95A6), fontSize: 11),
    ),
  );
}

Map<String, dynamic> _map(Object? value) =>
    value is Map ? Map<String, dynamic>.from(value) : {};

List<Map<String, dynamic>> _maps(Object? value) =>
    (value as List<dynamic>? ?? const [])
        .whereType<Map>()
        .map(Map<String, dynamic>.from)
        .toList();

String _duration(Object? value) {
  final seconds = (value as num?)?.toInt() ?? 0;
  return [
    seconds ~/ 3600,
    (seconds % 3600) ~/ 60,
    seconds % 60,
  ].map((part) => part.toString().padLeft(2, '0')).join(':');
}

Color _stateColor(String state) => switch (state) {
  'available' => const Color(0xFF2EAD70),
  'talking' || 'busy' => Colors.red,
  'ringing' => Colors.blue,
  'break' || 'hold' => Colors.orange,
  _ => Colors.grey,
};

class _QueueLayoutStore {
  static Future<File> _file() async {
    final localAppData = Platform.environment['LOCALAPPDATA'] ?? '.';
    return File(
      '$localAppData${Platform.pathSeparator}AsteraAgent'
      '${Platform.pathSeparator}config${Platform.pathSeparator}queue_layout.json',
    );
  }

  static Future<List<String>> load(String key) async {
    try {
      final file = await _file();
      if (!await file.exists()) return const [];
      final root = jsonDecode(await file.readAsString());
      if (root is! Map) return const [];
      return (root[key] as List<dynamic>? ?? const [])
          .map((value) => '$value')
          .toList();
    } catch (_) {
      return const [];
    }
  }

  static Future<void> save(String key, List<String> order) async {
    final file = await _file();
    await file.parent.create(recursive: true);
    Map<String, dynamic> root = {};
    if (await file.exists()) {
      try {
        root = Map<String, dynamic>.from(
          jsonDecode(await file.readAsString()) as Map,
        );
      } catch (_) {
        root = {};
      }
    }
    root[key] = order;
    await file.writeAsString(
      const JsonEncoder.withIndent('  ').convert(root),
      flush: true,
    );
  }
}
