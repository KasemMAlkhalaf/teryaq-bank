import 'package:flutter/material.dart';

import '../../core/api/models.dart';
import '../../core/money.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';
import '../../widgets/brand.dart';
import '../agent/agent_screen.dart';
import '../kyc/kyc_screen.dart';
import '../merchant/merchant_screen.dart';
import '../pay/mandate_screens.dart';
import 'pin_screen.dart';

/// Profile, verification level, PIN, business screens and sign-out.
class AccountTab extends StatefulWidget {
  const AccountTab({super.key});

  @override
  State<AccountTab> createState() => _AccountTabState();
}

class _AccountTabState extends State<AccountTab> {
  late Future<MerchantAccount?> _merchant = AppScope.of(context).api.myMerchant();

  Future<void> _open(Widget screen) async {
    await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => screen));
    if (!mounted) return;
    setState(() { _merchant = AppScope.of(context).api.myMerchant(); });
  }

  Future<void> _logout({bool everywhere = false}) async {
    final ok = await showDialog<bool>(
      context: context,
      builder: (_) => AlertDialog(
        title: Text(everywhere ? 'الخروج من كل الأجهزة؟' : 'تسجيل الخروج؟'),
        actions: [
          TextButton(onPressed: () => Navigator.pop(context, false), child: const Text('رجوع')),
          FilledButton(onPressed: () => Navigator.pop(context, true), child: const Text('خروج')),
        ],
      ),
    );
    if (ok == true && mounted) await AppScope.of(context).session.logout(everywhere: everywhere);
  }

  @override
  Widget build(BuildContext context) {
    final user = AppScope.of(context).session.user!;
    return ListView(
      padding: const EdgeInsets.all(16),
      children: [
        BrandHero(
          child: Row(
            children: [
              CircleAvatar(
                radius: 28,
                backgroundColor: Colors.white,
                child: Text(user.name.characters.first, style: const TextStyle(color: BrandColors.forest, fontWeight: FontWeight.w800, fontSize: 22)),
              ),
              const SizedBox(width: 14),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(user.name, style: const TextStyle(color: Colors.white, fontWeight: FontWeight.w800, fontSize: 18)),
                    Text(formatPhone(user.phone), textDirection: TextDirection.ltr, style: const TextStyle(color: Colors.white70, fontFeatures: tabular)),
                    if (user.kycLabel.isNotEmpty) ...[
                      const SizedBox(height: 6),
                      Container(
                        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 3),
                        decoration: BoxDecoration(color: Colors.white.withValues(alpha: .15), borderRadius: BorderRadius.circular(20)),
                        child: Row(
                          mainAxisSize: MainAxisSize.min,
                          children: [
                            const Icon(Icons.verified_rounded, color: BrandColors.leaf, size: 14),
                            const SizedBox(width: 4),
                            Text(user.kycLabel, style: const TextStyle(color: Colors.white, fontSize: 12, fontWeight: FontWeight.w700)),
                          ],
                        ),
                      ),
                    ],
                  ],
                ),
              ),
            ],
          ),
        ),
        const _Group('الأمان والتوثيق'),
        Card(
          child: Column(children: [
            ListTile(
              leading: const IconTile(Icons.verified_user_outlined, size: 40),
              title: const Text('توثيق الهوية'),
              subtitle: Text(user.kycLabel),
              trailing: const Icon(Icons.chevron_left_rounded, color: BrandColors.textMuted),
              onTap: () => _open(const KycScreen()),
            ),
            ListTile(
              leading: const IconTile(Icons.pin_outlined, size: 40),
              title: const Text('الرقم السري للعمليات'),
              subtitle: Text(user.pinSet ? 'مُفعّل' : 'لم يُنشأ بعد'),
              trailing: const Icon(Icons.chevron_left_rounded, color: BrandColors.textMuted),
              onTap: () => _open(const PinScreen()),
            ),
            ListTile(
              key: const ValueKey('mandates'),
              leading: const IconTile(Icons.autorenew_rounded, size: 40),
              title: const Text('الخصم التلقائي'),
              subtitle: const Text('الجهات المسموح لها بالخصم من محفظتك'),
              trailing: const Icon(Icons.chevron_left_rounded, color: BrandColors.textMuted),
              onTap: () => _open(const MandatesScreen()),
            ),
          ]),
        ),
        const _Group('الأعمال'),
        FutureBuilder<MerchantAccount?>(
          future: _merchant,
          builder: (context, snap) {
            final m = snap.data;
            return Card(
              child: Column(children: [
                if (m != null)
                  ListTile(
                    key: const ValueKey('merchant'),
                    leading: const IconTile(Icons.storefront_outlined, size: 40),
                    title: Text(m.name),
                    subtitle: Text('حساب التاجر · ${m.statusLabel}'),
                    trailing: const Icon(Icons.chevron_left_rounded, color: BrandColors.textMuted),
                    onTap: m.active ? () => _open(const MerchantScreen()) : null,
                  ),
                if (user.isAgent)
                  ListTile(
                    key: const ValueKey('agent'),
                    leading: const IconTile(Icons.store_mall_directory_outlined, size: 40),
                    title: const Text('نقطة الوكيل'),
                    subtitle: const Text('إيداع وسحب نقدي للعملاء'),
                    trailing: const Icon(Icons.chevron_left_rounded, color: BrandColors.textMuted),
                    onTap: () => _open(const AgentScreen()),
                  ),
                if (m == null && !user.isAgent)
                  const ListTile(
                    leading: IconTile(Icons.storefront_outlined, size: 40, color: BrandColors.textMuted, background: Color(0xFFF0F4F2)),
                    title: Text('حساب تاجر'),
                    subtitle: Text('لقبول المدفوعات في متجرك تواصل معنا بعد توثيق هويتك.'),
                  ),
              ]),
            );
          },
        ),
        const _Group('الجلسة'),
        Card(
          child: Column(children: [
            ListTile(leading: const IconTile(Icons.logout_rounded, size: 40, color: BrandColors.text, background: Color(0xFFF0F4F2)), title: const Text('تسجيل الخروج'), onTap: _logout),
            ListTile(leading: const IconTile(Icons.devices_other_rounded, size: 40, color: BrandColors.danger, background: BrandColors.dangerBg), title: const Text('الخروج من كل الأجهزة', style: TextStyle(color: BrandColors.danger)), onTap: () => _logout(everywhere: true)),
          ]),
        ),
        const SizedBox(height: 28),
        const Center(child: Opacity(opacity: .5, child: BrandMark(size: 28))),
        const SizedBox(height: 6),
        const Text('ترياق بنك · نسخة تجريبية', textAlign: TextAlign.center, style: TextStyle(color: BrandColors.textMuted, fontSize: 12)),
      ],
    );
  }
}

class _Group extends StatelessWidget {
  const _Group(this.title);

  final String title;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.fromLTRB(4, 18, 4, 8),
    child: Text(title, style: const TextStyle(color: BrandColors.textMuted, fontWeight: FontWeight.w700, fontSize: 13)),
  );
}
