import 'package:flutter/material.dart';

import '../core/api/api_client.dart';
import '../core/scope.dart';
import '../core/theme.dart';

/// Asks for the 6-digit transaction PIN on an in-app keypad (the system
/// keyboard, and its suggestions, never see it). Returns null if dismissed.
Future<String?> askPin(BuildContext context, {required String title, String? subtitle, String? error}) {
  return showModalBottomSheet<String>(
    context: context,
    isScrollControlled: true,
    useSafeArea: true,
    backgroundColor: BrandColors.surface,
    shape: const RoundedRectangleBorder(borderRadius: BorderRadius.vertical(top: Radius.circular(24))),
    builder: (_) => _PinSheet(title: title, subtitle: subtitle, error: error),
  );
}

/// Runs a money action that needs the PIN. A wrong PIN asks again (showing
/// how many tries are left); any other failure is shown and ends it.
Future<T?> withPin<T>(
  BuildContext context, {
  required String title,
  String? subtitle,
  required Future<T> Function(String pin) action,
}) async {
  String? error;
  while (context.mounted) {
    final pin = await askPin(context, title: title, subtitle: subtitle, error: error);
    if (pin == null || !context.mounted) return null;
    try {
      return await action(pin);
    } on ApiException catch (e) {
      if (e.code == 'pin_invalid') {
        error = e.message;
        continue;
      }
      if (context.mounted) showMessage(context, e.message, error: true);
      return null;
    }
  }
  return null;
}

class _PinSheet extends StatefulWidget {
  const _PinSheet({required this.title, this.subtitle, this.error});

  final String title;
  final String? subtitle;
  final String? error;

  @override
  State<_PinSheet> createState() => _PinSheetState();
}

class _PinSheetState extends State<_PinSheet> {
  String _pin = '';

  void _tap(String digit) {
    if (_pin.length >= 6) return;
    setState(() => _pin += digit);
    if (_pin.length == 6) {
      Future.delayed(const Duration(milliseconds: 120), () {
        if (mounted) Navigator.of(context).pop(_pin);
      });
    }
  }

  void _back() {
    if (_pin.isNotEmpty) setState(() => _pin = _pin.substring(0, _pin.length - 1));
  }

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.fromLTRB(24, 16, 24, 24),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          Container(width: 40, height: 4, decoration: BoxDecoration(color: BrandColors.border, borderRadius: BorderRadius.circular(2))),
          const SizedBox(height: 16),
          const Icon(Icons.lock_outline, color: BrandColors.primary, size: 32),
          const SizedBox(height: 8),
          Text(widget.title, style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w700), textAlign: TextAlign.center),
          if (widget.subtitle != null)
            Padding(
              padding: const EdgeInsets.only(top: 4),
              child: Text(widget.subtitle!, style: const TextStyle(color: BrandColors.textMuted), textAlign: TextAlign.center),
            ),
          const SizedBox(height: 20),
          Semantics(
            label: 'الرقم السري، أُدخل ${_pin.length} من 6',
            child: Directionality(
              textDirection: TextDirection.ltr,
              child: Row(
                mainAxisAlignment: MainAxisAlignment.center,
                children: [
                  for (var i = 0; i < 6; i++)
                    AnimatedContainer(
                      duration: const Duration(milliseconds: 120),
                      margin: const EdgeInsets.symmetric(horizontal: 7),
                      width: 14,
                      height: 14,
                      decoration: BoxDecoration(
                        shape: BoxShape.circle,
                        color: i < _pin.length ? BrandColors.primary : Colors.transparent,
                        border: Border.all(color: BrandColors.primary, width: 2),
                      ),
                    ),
                ],
              ),
            ),
          ),
          if (widget.error != null)
            Padding(
              padding: const EdgeInsets.only(top: 12),
              child: Text(widget.error!, style: const TextStyle(color: BrandColors.danger), textAlign: TextAlign.center),
            ),
          const SizedBox(height: 16),
          Directionality(
            textDirection: TextDirection.ltr,
            child: GridView.count(
              shrinkWrap: true,
              physics: const NeverScrollableScrollPhysics(),
              crossAxisCount: 3,
              childAspectRatio: 1.9,
              children: [
                for (final d in ['1', '2', '3', '4', '5', '6', '7', '8', '9']) _key(d),
                const SizedBox.shrink(),
                _key('0'),
                IconButton(onPressed: _back, tooltip: 'حذف', icon: const Icon(Icons.backspace_outlined)),
              ],
            ),
          ),
        ],
      ),
    );
  }

  Widget _key(String d) => TextButton(
    key: ValueKey('pin-$d'),
    onPressed: () => _tap(d),
    child: Text(d, style: const TextStyle(fontSize: 24, fontWeight: FontWeight.w600, color: BrandColors.text)),
  );
}
