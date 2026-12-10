import 'package:flutter/material.dart';

import '../../core/api/models.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';
import '../../widgets/brand.dart';
import '../../widgets/common.dart';

/// The full statement, page by page, filterable by kind.
class HistoryTab extends StatefulWidget {
  const HistoryTab({super.key});

  @override
  State<HistoryTab> createState() => _HistoryTabState();
}

class _HistoryTabState extends State<HistoryTab> {
  static const _filters = [
    (null, 'الكل'),
    ('transfer', 'تحويلات'),
    ('payment', 'مدفوعات'),
    ('deposit', 'إيداعات'),
    ('withdrawal', 'سحوبات'),
    ('refund', 'مستردات'),
  ];

  final _items = <Movement>[];
  String? _type;
  int _page = 0;
  bool _hasMore = true;
  bool _loading = false;
  Object? _error;
  ValueNotifier<int>? _version;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    final version = AppScope.of(context).session.walletVersion;
    if (_version != version) {
      _version?.removeListener(_restart);
      _version = version..addListener(_restart);
      // Not during this build: load right after the first frame.
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (mounted) _restart();
      });
    }
  }

  @override
  void dispose() {
    _version?.removeListener(_restart);
    super.dispose();
  }

  void _restart() {
    _items.clear();
    _page = 0;
    _hasMore = true;
    _error = null;
    _more();
  }

  Future<void> _more() async {
    if (_loading || !_hasMore) return;
    setState(() => _loading = true);
    try {
      final page = await AppScope.of(context).api.movements(page: _page + 1, type: _type);
      setState(() {
        _items.addAll(page.items);
        _page = page.page;
        _hasMore = page.hasMore;
      });
    } catch (e) {
      setState(() => _error = e);
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Column(
      children: [
        SizedBox(
          height: 52,
          child: ListView(
            scrollDirection: Axis.horizontal,
            padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
            children: [
              for (final (type, label) in _filters)
                Padding(
                  padding: const EdgeInsets.symmetric(horizontal: 4),
                  child: ChoiceChip(
                    label: Text(label),
                    selected: _type == type,
                    onSelected: (_) {
                      _type = type;
                      _restart();
                    },
                  ),
                ),
            ],
          ),
        ),
        Expanded(
          child: RefreshIndicator(
            onRefresh: () async => _restart(),
            child: NotificationListener<ScrollNotification>(
              onNotification: (n) {
                if (n.metrics.pixels > n.metrics.maxScrollExtent - 200) _more();
                return false;
              },
              child: ListView(
                padding: const EdgeInsets.symmetric(horizontal: 16),
                children: [
                  for (final (day, items) in _byDay(_items)) ...[
                    Padding(
                      padding: const EdgeInsets.fromLTRB(4, 14, 4, 8),
                      child: Text(day, style: const TextStyle(color: BrandColors.textMuted, fontWeight: FontWeight.w700, fontSize: 13)),
                    ),
                    Card(
                      clipBehavior: Clip.antiAlias,
                      child: Column(
                        children: [
                          for (var i = 0; i < items.length; i++) ...[
                            if (i > 0) const Divider(indent: 70),
                            MovementTile(items[i]),
                          ],
                        ],
                      ),
                    ),
                  ],
                  const SizedBox(height: 16),
                  if (_loading) const Padding(padding: EdgeInsets.all(24), child: Center(child: CircularProgressIndicator())),
                  if (_error != null) Banner2(text: errorText(_error!), danger: true, action: 'إعادة', onTap: _restart),
                  if (!_loading && _items.isEmpty && _error == null)
                    const Padding(
                      padding: EdgeInsets.all(48),
                      child: Column(
                        children: [
                          IconTile(Icons.receipt_long_rounded, size: 56),
                          SizedBox(height: 12),
                          Text('لا عمليات هنا بعد.', textAlign: TextAlign.center, style: TextStyle(color: BrandColors.textMuted)),
                        ],
                      ),
                    ),
                ],
              ),
            ),
          ),
        ),
      ],
    );
  }
}

/// Movements grouped under "اليوم" / "أمس" / a date, newest first.
List<(String, List<Movement>)> _byDay(List<Movement> items) {
  final now = DateTime.now();
  final today = DateTime(now.year, now.month, now.day);
  String label(DateTime t) {
    final diff = today.difference(DateTime(t.year, t.month, t.day)).inDays;
    if (diff == 0) return 'اليوم';
    if (diff == 1) return 'أمس';
    return '${t.year}/${t.month.toString().padLeft(2, '0')}/${t.day.toString().padLeft(2, '0')}';
  }

  final out = <(String, List<Movement>)>[];
  for (final m in items) {
    final l = label(m.postedAt);
    if (out.isEmpty || out.last.$1 != l) out.add((l, <Movement>[]));
    out.last.$2.add(m);
  }
  return out;
}
