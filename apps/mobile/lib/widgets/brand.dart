import 'package:flutter/material.dart';

import '../core/theme.dart';

/// The Teryaq mark (cut from the brand sheet, `teryaq-platform/brand`).
class BrandMark extends StatelessWidget {
  const BrandMark({super.key, this.size = 40, this.white = false});

  final double size;

  /// White mark for the deep green surfaces.
  final bool white;

  @override
  Widget build(BuildContext context) => Image.asset(
    white ? 'assets/images/mark_white.png' : 'assets/images/mark.png',
    height: size,
    filterQuality: FilterQuality.medium,
    errorBuilder: (_, _, _) => Icon(Icons.eco_rounded, size: size * .8, color: white ? Colors.white : BrandColors.primary),
  );
}

/// A rounded tinted square holding an icon (actions, statement lines).
class IconTile extends StatelessWidget {
  const IconTile(this.icon, {super.key, this.size = 48, this.color = BrandColors.primary, this.background = BrandColors.mint});

  final IconData icon;
  final double size;
  final Color color;
  final Color background;

  @override
  Widget build(BuildContext context) => Container(
    width: size,
    height: size,
    decoration: BoxDecoration(color: background, borderRadius: BorderRadius.circular(size * .32)),
    child: Icon(icon, color: color, size: size * .48),
  );
}

/// "آخر العمليات ......... عرض الكل"
class SectionHeader extends StatelessWidget {
  const SectionHeader(this.title, {super.key, this.action, this.onAction});

  final String title;
  final String? action;
  final VoidCallback? onAction;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.only(top: 8, bottom: 8),
    child: Row(
      children: [
        Expanded(child: Text(title, style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w800))),
        if (action != null)
          TextButton(
            onPressed: onAction,
            style: TextButton.styleFrom(visualDensity: VisualDensity.compact),
            child: Text(action!),
          ),
      ],
    ),
  );
}

/// A big hero area in the brand gradient with the mark as a faint watermark.
class BrandHero extends StatelessWidget {
  const BrandHero({super.key, required this.child, this.padding = const EdgeInsets.all(20), this.radius = 24});

  final Widget child;
  final EdgeInsets padding;
  final double radius;

  @override
  Widget build(BuildContext context) => Container(
    clipBehavior: Clip.antiAlias,
    decoration: BoxDecoration(
      gradient: BrandColors.heroGradient,
      borderRadius: BorderRadius.circular(radius),
      boxShadow: const [BoxShadow(color: Color(0x220F4C42), blurRadius: 20, offset: Offset(0, 6))],
    ),
    child: Stack(
      children: [
        PositionedDirectional(
          end: -30,
          bottom: -40,
          child: Opacity(opacity: .08, child: const BrandMark(size: 190, white: true)),
        ),
        Padding(padding: padding, child: child),
      ],
    ),
  );
}
