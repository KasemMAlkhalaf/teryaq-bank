import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../core/api/models.dart';
import '../../core/money.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';
import '../../widgets/brand.dart';
import '../../widgets/common.dart';
import '../account/pin_screen.dart';
import '../agent/agent_screen.dart';
import '../bills/bills_screen.dart';
import '../cards/cards_screen.dart';
import '../cash_out/cash_out_screen.dart';
import '../kyc/kyc_screen.dart';
import '../pay/scan_screen.dart';
import '../receive/receive_screen.dart';
import '../send/send_screen.dart';

/// Balance, wallet number, quick actions and the latest movements.
class HomeTab extends StatefulWidget {
  const HomeTab({super.key, required this.onSeeAll});

  final VoidCallback onSeeAll;

  @override
  State<HomeTab> createState() => _HomeTabState();
}

class _HomeTabState extends State<HomeTab> {
  Future<(Wallet, List<Movement>)>? _load;

  /// An agent's float: a second balance besides the personal wallet.
  Future<AgentFloat>? _agent;
  bool _hideBalance = false;
  ValueNotifier<int>? _version;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    final version = AppScope.of(context).session.walletVersion;
    if (_version != version) {
      _version?.removeListener(_reload);
      _version = version..addListener(_reload);
      // Not during this build: load right after the first frame.
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (mounted) _reload();
      });
    }
  }

  @override
  void dispose() {
    _version?.removeListener(_reload);
    super.dispose();
  }

  void _reload() {
    final scope = AppScope.of(context);
    final api = scope.api;
    setState(() {
      _load = () async {
        final results = await Future.wait([api.wallet(), api.movements(perPage: 5)]);
        return (results[0] as Wallet, (results[1] as Paged<Movement>).items);
      }();
      _agent = scope.session.user?.isAgent == true ? api.agentFloat() : null;
    });
    _agent?.ignore();
    // If the screen goes away before this finishes (e.g. the session
    // ended), its error must not go unhandled.
    _load!.ignore();
  }

  Future<void> _open(Widget screen) async {
    await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => screen));
    _reload();
  }

  @override
  Widget build(BuildContext context) {
    final user = AppScope.of(context).session.user!;
    return RefreshIndicator(
      onRefresh: () async {
        _reload();
        await _load;
      },
      child: FutureBuilder<(Wallet, List<Movement>)>(
        future: _load,
        builder: (context, snap) {
          final children = <Widget>[_Greeting(user: user, onRefresh: _reload), const SizedBox(height: 16)];

          if (snap.hasError) {
            children.add(Banner2(text: errorText(snap.error!), danger: true, action: 'إعادة', onTap: _reload));
          } else if (!snap.hasData) {
            children.add(const Padding(padding: EdgeInsets.all(48), child: Center(child: CircularProgressIndicator())));
          } else {
            final (wallet, recent) = snap.data!;
            children.addAll([
              _BalanceCard(wallet: wallet, hidden: _hideBalance, onToggle: () => setState(() => _hideBalance = !_hideBalance)),
              const SizedBox(height: 16),
              if (_agent != null) ...[
                _AgentCard(float: _agent!, hidden: _hideBalance, onTap: () => _open(const AgentScreen())),
                const SizedBox(height: 16),
              ],
              ..._notices(wallet, user),
              _Actions(onOpen: _open),
              const SizedBox(height: 12),
              SectionHeader('آخر العمليات', action: 'عرض الكل', onAction: widget.onSeeAll),
              if (recent.isEmpty)
                const _EmptyMovements()
              else
                Card(
                  clipBehavior: Clip.antiAlias,
                  child: Column(
                    children: [
                      for (var i = 0; i < recent.length; i++) ...[
                        if (i > 0) const Divider(indent: 70),
                        MovementTile(recent[i]),
                      ],
                    ],
                  ),
                ),
            ]);
          }
          return ListView(padding: const EdgeInsets.fromLTRB(16, 4, 16, 28), children: children);
        },
      ),
    );
  }

  List<Widget> _notices(Wallet wallet, User user) => [
    if (wallet.frozen) ...[
      const Banner2(text: 'محفظتك مجمّدة حالياً. تواصل مع خدمة العملاء.', icon: Icons.ac_unit_rounded, danger: true),
      const SizedBox(height: 10),
    ],
    if (wallet.securityHoldUntil != null && wallet.securityHoldUntil!.isAfter(DateTime.now())) ...[
      const Banner2(text: 'حفاظاً على أمانك بعد إعادة التعيين، الإرسال متوقف مؤقتاً لمدة 24 ساعة.', icon: Icons.shield_outlined),
      const SizedBox(height: 10),
    ],
    if (!wallet.pinSet) ...[
      Banner2(text: 'أنشئ رقمك السري للعمليات لتتمكن من الإرسال والدفع.', icon: Icons.pin_outlined, action: 'إنشاء', onTap: () => _open(const PinScreen())),
      const SizedBox(height: 10),
    ],
    if (wallet.kycLevel < 2) ...[
      Banner2(text: 'وثّق هويتك لرفع حدودك اليومية عشر مرات.', icon: Icons.verified_user_outlined, action: 'توثيق', onTap: () => _open(const KycScreen())),
      const SizedBox(height: 16),
    ],
  ];
}

/// For agents: the float they sell to customers for cash, kept apart from
/// their own wallet above. Opens the agent's point of sale.
class _AgentCard extends StatelessWidget {
  const _AgentCard({required this.float, required this.hidden, required this.onTap});

  final Future<AgentFloat> float;
  final bool hidden;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) => FutureBuilder<AgentFloat>(
    future: float,
    builder: (context, snap) => Card(
      key: const ValueKey('agent-float'),
      clipBehavior: Clip.antiAlias,
      child: ListTile(
        onTap: onTap,
        leading: const IconTile(Icons.store_mall_directory_outlined, size: 40),
        title: const Text('رصيد الوكيل', style: TextStyle(fontWeight: FontWeight.w700)),
        subtitle: Text(snap.data?.businessName ?? 'نقطة الإيداع والسحب النقدي'),
        trailing: Row(
          mainAxisSize: MainAxisSize.min,
          children: [
            Text(
              snap.hasError
                  ? 'تعذّر التحميل'
                  : !snap.hasData
                  ? '…'
                  : hidden
                  ? '••••••'
                  : Money.format(snap.data!.balance),
              style: const TextStyle(fontWeight: FontWeight.w800, fontFeatures: tabular),
            ),
            const SizedBox(width: 4),
            const Icon(Icons.chevron_left_rounded, color: BrandColors.textMuted),
          ],
        ),
      ),
    ),
  );
}

class _Greeting extends StatelessWidget {
  const _Greeting({required this.user, required this.onRefresh});

  final User user;
  final VoidCallback onRefresh;

  @override
  Widget build(BuildContext context) {
    final first = user.name.split(' ').first;
    return Row(
      children: [
        CircleAvatar(
          radius: 24,
          backgroundColor: BrandColors.mint,
          child: Text(
            first.isEmpty ? '؟' : first.characters.first,
            style: const TextStyle(color: BrandColors.forest, fontWeight: FontWeight.w800, fontSize: 18),
          ),
        ),
        const SizedBox(width: 12),
        Expanded(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text('مرحباً $first', style: const TextStyle(fontSize: 19, fontWeight: FontWeight.w800)),
              if (user.kycLabel.isNotEmpty)
                Row(
                  children: [
                    const Icon(Icons.verified_rounded, size: 15, color: BrandColors.leaf),
                    const SizedBox(width: 4),
                    Text('مستوى التوثيق: ${user.kycLabel}', style: const TextStyle(color: BrandColors.textMuted, fontSize: 12.5)),
                  ],
                ),
            ],
          ),
        ),
        IconButton(
          tooltip: 'تحديث',
          onPressed: onRefresh,
          icon: const Icon(Icons.refresh_rounded, color: BrandColors.textMuted),
        ),
      ],
    );
  }
}

class _BalanceCard extends StatelessWidget {
  const _BalanceCard({required this.wallet, required this.hidden, required this.onToggle});

  final Wallet wallet;
  final bool hidden;
  final VoidCallback onToggle;

  @override
  Widget build(BuildContext context) {
    return BrandHero(
      padding: const EdgeInsets.fromLTRB(20, 14, 12, 18),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              const Text('الرصيد المتاح', style: TextStyle(color: Colors.white70, fontWeight: FontWeight.w600)),
              const Spacer(),
              IconButton(
                tooltip: hidden ? 'إظهار الرصيد' : 'إخفاء الرصيد',
                onPressed: onToggle,
                icon: Icon(hidden ? Icons.visibility_outlined : Icons.visibility_off_outlined, color: Colors.white70),
              ),
            ],
          ),
          FittedBox(
            fit: BoxFit.scaleDown,
            alignment: AlignmentDirectional.centerStart,
            child: Text(
              hidden ? '••••••' : Money.format(wallet.balance),
              key: const ValueKey('balance'),
              style: const TextStyle(color: Colors.white, fontSize: 34, fontWeight: FontWeight.w800, fontFeatures: tabular, height: 1.3),
            ),
          ),
          const SizedBox(height: 18),
          Row(
            children: [
              Flexible(
                child: FittedBox(
                  fit: BoxFit.scaleDown,
                  alignment: AlignmentDirectional.centerStart,
                  child: Material(
                color: Colors.white.withValues(alpha: .14),
                borderRadius: BorderRadius.circular(20),
                child: InkWell(
                  borderRadius: BorderRadius.circular(20),
                  onTap: () {
                    Clipboard.setData(ClipboardData(text: wallet.number));
                    showMessage(context, 'نُسخ رقم المحفظة');
                  },
                  child: Padding(
                    padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 6),
                    child: Row(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        Text(
                          formatWalletNumber(wallet.number),
                          textDirection: TextDirection.ltr,
                          style: const TextStyle(color: Colors.white, letterSpacing: 1.4, fontWeight: FontWeight.w700, fontFeatures: tabular),
                        ),
                        const SizedBox(width: 8),
                        const Icon(Icons.copy_rounded, color: Colors.white70, size: 15),
                      ],
                    ),
                  ),
                ),
                  ),
                ),
              ),
            ],
          ),
        ],
      ),
    );
  }
}

class _Actions extends StatelessWidget {
  const _Actions({required this.onOpen});

  final Future<void> Function(Widget) onOpen;

  @override
  Widget build(BuildContext context) {
    final main = [
      (Icons.north_east_rounded, 'إرسال', const SendScreen()),
      (Icons.south_west_rounded, 'استقبال', const ReceiveScreen()),
      (Icons.qr_code_scanner_rounded, 'دفع QR', const ScanScreen()),
      (Icons.payments_rounded, 'سحب نقدي', const CashOutScreen()),
    ];
    final services = [
      (Icons.receipt_long_rounded, 'الفواتير', 'كهرباء، مياه، هاتف', const BillsScreen()),
      (Icons.credit_card_rounded, 'بطاقاتي', 'بطاقة افتراضية', const CardsScreen()),
    ];
    return Column(
      children: [
        Card(
          child: Padding(
            padding: const EdgeInsets.symmetric(vertical: 14, horizontal: 6),
            child: Row(
              children: [
                for (final (icon, label, screen) in main)
                  Expanded(
                    child: InkWell(
                      borderRadius: BorderRadius.circular(16),
                      onTap: () => onOpen(screen),
                      child: Padding(
                        padding: const EdgeInsets.symmetric(vertical: 6),
                        child: Column(
                          mainAxisSize: MainAxisSize.min,
                          children: [
                            IconTile(icon, size: 50),
                            const SizedBox(height: 8),
                            Text(label, style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 12.5)),
                          ],
                        ),
                      ),
                    ),
                  ),
              ],
            ),
          ),
        ),
        const SizedBox(height: 12),
        Row(
          children: [
            for (var i = 0; i < services.length; i++) ...[
              if (i > 0) const SizedBox(width: 12),
              Expanded(
                child: Card(
                  clipBehavior: Clip.antiAlias,
                  child: InkWell(
                    onTap: () => onOpen(services[i].$4),
                    child: Padding(
                      padding: const EdgeInsets.all(12),
                      child: Row(
                        children: [
                          IconTile(services[i].$1, size: 42, color: BrandColors.forest, background: const Color(0xFFEFF6E6)),
                          const SizedBox(width: 10),
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(services[i].$2, style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 14)),
                                Text(services[i].$3, maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(color: BrandColors.textMuted, fontSize: 11.5)),
                              ],
                            ),
                          ),
                        ],
                      ),
                    ),
                  ),
                ),
              ),
            ],
          ],
        ),
      ],
    );
  }
}

class _EmptyMovements extends StatelessWidget {
  const _EmptyMovements();

  @override
  Widget build(BuildContext context) => const Card(
    child: Padding(
      padding: EdgeInsets.symmetric(vertical: 28, horizontal: 20),
      child: Column(
        children: [
          IconTile(Icons.receipt_long_rounded, size: 52),
          SizedBox(height: 12),
          Text('لا عمليات بعد', style: TextStyle(fontWeight: FontWeight.w800)),
          SizedBox(height: 4),
          Text('اشحن محفظتك لدى أقرب وكيل.', textAlign: TextAlign.center, style: TextStyle(color: BrandColors.textMuted)),
        ],
      ),
    ),
  );
}
