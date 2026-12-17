import 'package:flutter/material.dart';

import '../../core/api/models.dart';
import '../../core/money.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';
import '../../widgets/brand.dart';
import '../../widgets/common.dart';
import '../../widgets/pin_pad.dart';

/// An automatic payment: a merchant's request to approve with the PIN, or
/// one already approved, which can be stopped here at any time.
class MandateScreen extends StatefulWidget {
  const MandateScreen({super.key, required this.id});

  final String id;

  @override
  State<MandateScreen> createState() => _MandateScreenState();
}

class _MandateScreenState extends State<MandateScreen> {
  late Future<Mandate> _load = AppScope.of(context).api.mandate(widget.id);

  Future<void> _approve(Mandate m) async {
    final api = AppScope.of(context).api;
    final done = await withPin<Mandate>(
      context,
      title: 'تفعيل الخصم التلقائي',
      subtitle: 'حتى ${Money.format(m.maxAmount)} لـ ${m.merchant}',
      action: (pin) => api.approveMandate(m.id, pin),
    );
    if (!mounted) return;
    setState(() { _load = done == null ? api.mandate(widget.id) : Future.value(done); });
    if (done != null) showMessage(context, 'تم تفعيل الخصم التلقائي.');
  }

  Future<void> _stop(Mandate m) async {
    final api = AppScope.of(context).api;
    final sure = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: const Text('إيقاف الخصم التلقائي؟'),
        content: Text('لن يستطيع ${m.merchant} الخصم من محفظتك بعد الآن.'),
        actions: [
          TextButton(onPressed: () => Navigator.pop(context, false), child: const Text('رجوع')),
          FilledButton(key: const ValueKey('stop-yes'), onPressed: () => Navigator.pop(context, true), child: const Text('إيقاف')),
        ],
      ),
    );
    if (sure != true) return;
    try {
      final done = await api.revokeMandate(m.id);
      if (mounted) setState(() { _load = Future.value(done); });
    } catch (e) {
      if (mounted) showMessage(context, errorText(e), error: true);
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: const Text('الخصم التلقائي')),
    body: FutureBuilder<Mandate>(
      future: _load,
      builder: (context, snap) {
        if (!snap.hasData) {
          return Center(child: snap.hasError ? Padding(padding: const EdgeInsets.all(24), child: Banner2(text: errorText(snap.error!), danger: true)) : const CircularProgressIndicator());
        }
        final m = snap.data!;
        return ListView(
          padding: const EdgeInsets.all(24),
          children: [
            const Center(child: IconTile(Icons.autorenew_rounded, size: 64)),
            const SizedBox(height: 10),
            Text(m.merchant, textAlign: TextAlign.center, style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w800)),
            Text(m.description, textAlign: TextAlign.center, style: const TextStyle(color: BrandColors.textMuted)),
            const SizedBox(height: 20),
            Card(
              child: Padding(
                padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 8),
                child: Column(children: [
                  InfoRow('الحد الأقصى لكل خصم', Money.format(m.maxAmount), strong: true),
                  InfoRow('عدد المرات', 'مرة واحدة كل ${m.intervalDays} يوماً على الأكثر'),
                  InfoRow('الحالة', m.statusLabel),
                ]),
              ),
            ),
            const SizedBox(height: 16),
            if (m.approvable) ...[
              const Banner2(text: 'بعد موافقتك يُخصم المبلغ من محفظتك عند كل تجديد دون طلب الرقم السري. يمكنك إيقافه متى شئت من «حسابي».'),
              const SizedBox(height: 16),
              FilledButton(key: const ValueKey('approve'), onPressed: () => _approve(m), child: const Text('أوافق، فعّل الخصم التلقائي')),
            ] else if (m.active)
              OutlinedButton(
                key: const ValueKey('stop'),
                style: OutlinedButton.styleFrom(foregroundColor: BrandColors.danger),
                onPressed: () => _stop(m),
                child: const Text('إيقاف الخصم التلقائي'),
              ),
          ],
        );
      },
    ),
  );
}

/// Everything the customer has approved, active ones first.
class MandatesScreen extends StatefulWidget {
  const MandatesScreen({super.key});

  @override
  State<MandatesScreen> createState() => _MandatesScreenState();
}

class _MandatesScreenState extends State<MandatesScreen> {
  late Future<List<Mandate>> _load = AppScope.of(context).api.mandates();

  Future<void> _open(Mandate m) async {
    await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => MandateScreen(id: m.id)));
    if (mounted) setState(() { _load = AppScope.of(context).api.mandates(); });
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: const Text('الخصم التلقائي')),
    body: FutureBuilder<List<Mandate>>(
      future: _load,
      builder: (context, snap) {
        if (!snap.hasData) {
          return Center(child: snap.hasError ? Padding(padding: const EdgeInsets.all(24), child: Banner2(text: errorText(snap.error!), danger: true)) : const CircularProgressIndicator());
        }
        if (snap.data!.isEmpty) return const Center(child: Text('لم تفعّل الخصم التلقائي لأي جهة.', style: TextStyle(color: BrandColors.textMuted)));
        return ListView(
          padding: const EdgeInsets.all(16),
          children: [
            for (final m in snap.data!)
              Card(
                child: ListTile(
                  key: ValueKey('mandate-${m.id}'),
                  leading: IconTile(Icons.autorenew_rounded, size: 40, color: m.active ? BrandColors.primary : BrandColors.textMuted),
                  title: Text(m.merchant),
                  subtitle: Text('${m.description} · حتى ${Money.format(m.maxAmount)} · ${m.statusLabel}'),
                  trailing: const Icon(Icons.chevron_left_rounded, color: BrandColors.textMuted),
                  onTap: () => _open(m),
                ),
              ),
          ],
        );
      },
    ),
  );
}
