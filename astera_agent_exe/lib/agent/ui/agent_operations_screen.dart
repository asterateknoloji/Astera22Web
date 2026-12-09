import 'dart:async';

import 'package:flutter/material.dart';

import '../models/agent_session.dart';
import '../services/agent_api_client.dart';

class AgentOperationsScreen extends StatefulWidget {
  const AgentOperationsScreen({
    required this.api,
    required this.session,
    required this.onLogout,
    super.key,
  });

  final AgentApiClient api;
  final AgentSession session;
  final Future<void> Function() onLogout;

  @override
  State<AgentOperationsScreen> createState() =>
      _AgentOperationsScreenState();
}

class _AgentOperationsScreenState extends State<AgentOperationsScreen> {
  late Map<String, dynamic> _snapshot;
  Timer? _timer;
  bool _busy = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    _snapshot = widget.session.snapshot;
    _timer = Timer.periodic(
      const Duration(seconds: 5),
      (_) => unawaited(_refresh()),
    );
  }

  @override
  void dispose() {
    _timer?.cancel();
    super.dispose();
  }

  Future<void> _refresh() async {
    if (_busy) return;
    try {
      final snapshot = await widget.api.snapshot();
      if (mounted) {
        setState(() {
          _snapshot = snapshot;
          _error = null;
        });
      }
    } on AgentApiException catch (error) {
      if (error.statusCode == 401) {
        await widget.onLogout();
        return;
      }
      if (mounted) setState(() => _error = error.message);
    } catch (error) {
      if (mounted) setState(() => _error = error.toString());
    }
  }

  Future<void> _breakAction({int? breakTypeId}) async {
    if (_busy) return;
    setState(() => _busy = true);
    try {
      final snapshot = breakTypeId == null
          ? await widget.api.endBreak()
          : await widget.api.startBreak(breakTypeId);
      if (mounted) {
        setState(() {
          _snapshot = snapshot;
          _error = null;
        });
      }
    } catch (error) {
      if (mounted) setState(() => _error = error.toString());
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final stats = _map(_snapshot['stats']);
    final activeBreak = _snapshot['active_break'] is Map
        ? _map(_snapshot['active_break'])
        : null;
    final queues = _list(_snapshot['queues']);
    final recentCalls = _list(_snapshot['recent_calls']);
    final waitingCalls = _list(_snapshot['waiting_calls']);

    return Scaffold(
      backgroundColor: const Color(0xFFF3F6FA),
      appBar: AppBar(
        title: Text(
          '${widget.session.displayName} · ${widget.session.extension}',
        ),
        actions: [
          IconButton(
            tooltip: 'Yenile',
            onPressed: _busy ? null : _refresh,
            icon: const Icon(Icons.refresh),
          ),
          TextButton.icon(
            onPressed: _busy ? null : widget.onLogout,
            icon: const Icon(Icons.logout),
            label: const Text('Çıkış'),
          ),
          const SizedBox(width: 8),
        ],
      ),
      body: RefreshIndicator(
        onRefresh: _refresh,
        child: ListView(
          padding: const EdgeInsets.all(16),
          children: [
            if (_error != null)
              Card(
                color: Colors.red.shade50,
                child: ListTile(
                  leading: const Icon(Icons.error_outline, color: Colors.red),
                  title: Text(_error!),
                ),
              ),
            _StatGrid(stats: stats, waitingCount: waitingCalls.length),
            const SizedBox(height: 12),
            _BreakPanel(
              activeBreak: activeBreak,
              breakTypes: _list(_snapshot['break_types']),
              busy: _busy,
              onStart: (id) => _breakAction(breakTypeId: id),
              onEnd: () => _breakAction(),
            ),
            const SizedBox(height: 12),
            Text('Kuyruklar', style: Theme.of(context).textTheme.titleLarge),
            const SizedBox(height: 6),
            if (queues.isEmpty)
              const _EmptyCard('Atanmış kuyruk bulunamadı')
            else
              ...queues.map((queue) => _QueueCard(queue: queue)),
            const SizedBox(height: 12),
            Text(
              'Son Çağrılar',
              style: Theme.of(context).textTheme.titleLarge,
            ),
            const SizedBox(height: 6),
            _RecentCalls(calls: recentCalls),
          ],
        ),
      ),
    );
  }

  static Map<String, dynamic> _map(Object? value) =>
      value is Map ? Map<String, dynamic>.from(value) : {};
  static List<Map<String, dynamic>> _list(Object? value) =>
      (value as List<dynamic>? ?? const [])
          .whereType<Map>()
          .map(Map<String, dynamic>.from)
          .toList();
}

class _StatGrid extends StatelessWidget {
  const _StatGrid({required this.stats, required this.waitingCount});

  final Map<String, dynamic> stats;
  final int waitingCount;

  @override
  Widget build(BuildContext context) {
    final values = [
      ('Toplam', stats['total']),
      ('Gelen Cevaplanan', stats['incoming_answered']),
      ('Gelen Kaçan', stats['incoming_missed']),
      ('Giden Cevaplanan', stats['outgoing_answered']),
      ('Bekleyen', waitingCount),
      ('Mola Süresi', _duration(stats['break_seconds'])),
    ];
    return Wrap(
      spacing: 10,
      runSpacing: 10,
      children: values
          .map(
            (item) => SizedBox(
              width: 170,
              child: Card(
                child: Padding(
                  padding: const EdgeInsets.all(14),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        item.$1,
                        style: const TextStyle(color: Color(0xFF69778C)),
                      ),
                      const SizedBox(height: 4),
                      Text(
                        '${item.$2 ?? 0}',
                        style: const TextStyle(
                          fontSize: 22,
                          fontWeight: FontWeight.w800,
                        ),
                      ),
                    ],
                  ),
                ),
              ),
            ),
          )
          .toList(),
    );
  }
}

class _BreakPanel extends StatelessWidget {
  const _BreakPanel({
    required this.activeBreak,
    required this.breakTypes,
    required this.busy,
    required this.onStart,
    required this.onEnd,
  });

  final Map<String, dynamic>? activeBreak;
  final List<Map<String, dynamic>> breakTypes;
  final bool busy;
  final ValueChanged<int> onStart;
  final VoidCallback onEnd;

  @override
  Widget build(BuildContext context) => Card(
    child: Padding(
      padding: const EdgeInsets.all(16),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text('Mola Durumu', style: Theme.of(context).textTheme.titleMedium),
          const SizedBox(height: 10),
          if (activeBreak != null)
            Row(
              children: [
                Expanded(
                  child: Text(
                    '${activeBreak!['name']} · ${_duration(activeBreak!['duration_seconds'])}',
                    style: const TextStyle(
                      color: Colors.orange,
                      fontWeight: FontWeight.w700,
                    ),
                  ),
                ),
                FilledButton.icon(
                  onPressed: busy ? null : onEnd,
                  icon: const Icon(Icons.play_arrow),
                  label: const Text('Molayı Bitir'),
                ),
              ],
            )
          else
            Wrap(
              spacing: 8,
              runSpacing: 8,
              children: breakTypes
                  .map(
                    (item) => OutlinedButton.icon(
                      onPressed: busy
                          ? null
                          : () => onStart(
                              (item['break_type_id'] as num).toInt(),
                            ),
                      icon: const Icon(Icons.coffee_outlined),
                      label: Text('${item['name']}'),
                    ),
                  )
                  .toList(),
            ),
        ],
      ),
    ),
  );
}

class _QueueCard extends StatelessWidget {
  const _QueueCard({required this.queue});
  final Map<String, dynamic> queue;

  @override
  Widget build(BuildContext context) => Card(
    child: ExpansionTile(
      initiallyExpanded: true,
      title: Text('${queue['id']} · ${queue['name']}'),
      subtitle: Text(
        'Müsait ${queue['available'] ?? 0} · Molada ${queue['paused'] ?? 0} · '
        'Cevaplanan ${queue['answered_today'] ?? 0} · Kaçan ${queue['abandoned_today'] ?? 0}',
      ),
      children: ((queue['members'] as List<dynamic>?) ?? const [])
          .whereType<Map>()
          .map(
            (member) => ListTile(
              dense: true,
              leading: Icon(
                Icons.circle,
                size: 12,
                color: _stateColor('${member['state']}'),
              ),
              title: Text('${member['name'] ?? member['extension']}'),
              subtitle: Text('${member['extension'] ?? ''}'),
              trailing: Text('${member['label'] ?? 'Bilinmiyor'}'),
            ),
          )
          .toList(),
    ),
  );
}

class _RecentCalls extends StatelessWidget {
  const _RecentCalls({required this.calls});
  final List<Map<String, dynamic>> calls;

  @override
  Widget build(BuildContext context) {
    if (calls.isEmpty) return const _EmptyCard('Henüz çağrı yok');
    return Card(
      child: SingleChildScrollView(
        scrollDirection: Axis.horizontal,
        child: DataTable(
          columns: const [
            DataColumn(label: Text('Tarih/Saat')),
            DataColumn(label: Text('Numara')),
            DataColumn(label: Text('Yön')),
            DataColumn(label: Text('Süre')),
            DataColumn(label: Text('Durum')),
          ],
          rows: calls.map((call) {
            final outgoing = call['direction'] == 'outgoing';
            return DataRow(
              cells: [
                DataCell(Text('${call['calldate'] ?? ''}')),
                DataCell(Text('${outgoing ? call['dst'] : call['src']}')),
                DataCell(Text(outgoing ? 'Giden' : 'Gelen')),
                DataCell(Text(_duration(call['billsec'] ?? call['duration']))),
                DataCell(Text('${call['disposition'] ?? ''}')),
              ],
            );
          }).toList(),
        ),
      ),
    );
  }
}

class _EmptyCard extends StatelessWidget {
  const _EmptyCard(this.message);
  final String message;

  @override
  Widget build(BuildContext context) =>
      Card(child: Padding(padding: const EdgeInsets.all(20), child: Text(message)));
}

String _duration(Object? value) {
  final seconds = (value as num?)?.toInt() ?? 0;
  final hours = seconds ~/ 3600;
  final minutes = (seconds % 3600) ~/ 60;
  final rest = seconds % 60;
  return [hours, minutes, rest]
      .map((part) => part.toString().padLeft(2, '0'))
      .join(':');
}

Color _stateColor(String state) => switch (state) {
  'available' => Colors.green,
  'talking' || 'busy' => Colors.red,
  'ringing' => Colors.blue,
  'break' || 'hold' => Colors.orange,
  _ => Colors.grey,
};
