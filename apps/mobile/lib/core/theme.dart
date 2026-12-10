import 'package:flutter/material.dart';

/// Teryaq brand colours, taken from the logo (see `teryaq-platform/brand`).
/// Shared by every Teryaq app; only the product accent differs.
abstract final class BrandColors {
  static const forest = Color(0xFF0F4C42);
  static const primary = Color(0xFF107262);
  static const emerald = Color(0xFF1A9C7E);
  static const leaf = Color(0xFF8CC152);
  static const mint = Color(0xFFE7F3EE);

  static const primaryDark = forest;
  static const accent = emerald;
  static const background = Color(0xFFF4F7F5);
  static const surface = Color(0xFFFFFFFF);
  static const text = Color(0xFF0F1F1B);
  static const textMuted = Color(0xFF5F6F6A);
  static const border = Color(0xFFE2E9E5);
  static const danger = Color(0xFFC62828);
  static const dangerBg = Color(0xFFFDECEC);
  static const warning = Color(0xFFB4630A);
  static const warningBg = Color(0xFFFDF3E1);
  static const incoming = Color(0xFF0E8A5F);
  static const incomingBg = Color(0xFFE3F5EC);

  /// The deep brand gradient (balance card, sign-in header, splash).
  static const heroGradient = LinearGradient(
    colors: [forest, primary, emerald],
    stops: [0, .62, 1],
    begin: AlignmentDirectional.topStart,
    end: AlignmentDirectional.bottomEnd,
  );
}

/// Soft brand shadow for raised cards.
const brandShadow = [BoxShadow(color: Color(0x0F0F4C42), blurRadius: 16, offset: Offset(0, 4))];

/// Same-width digits so amounts line up.
const tabular = [FontFeature.tabularFigures()];

/// Cairo for every text style. (Passing ThemeData.light().textTheme as
/// `textTheme:` would bring Roboto back over `fontFamily`, so the text theme
/// is recoloured from the one ThemeData builds with Cairo.)
ThemeData buildTheme() {
  final scheme = ColorScheme.fromSeed(
    seedColor: BrandColors.primary,
    primary: BrandColors.primary,
    onPrimary: Colors.white,
    primaryContainer: BrandColors.mint,
    onPrimaryContainer: BrandColors.forest,
    secondary: BrandColors.emerald,
    secondaryContainer: BrandColors.mint,
    onSecondaryContainer: BrandColors.forest,
    tertiary: BrandColors.leaf,
    surface: BrandColors.surface,
    onSurface: BrandColors.text,
    onSurfaceVariant: BrandColors.textMuted,
    outline: BrandColors.border,
    outlineVariant: BrandColors.border,
    error: BrandColors.danger,
  );
  const radius12 = BorderRadius.all(Radius.circular(12));
  const radius16 = BorderRadius.all(Radius.circular(16));
  const label = TextStyle(fontFamily: 'Cairo', fontSize: 16, fontWeight: FontWeight.w700);
  final theme = ThemeData(
    useMaterial3: true,
    colorScheme: scheme,
    fontFamily: 'Cairo',
    scaffoldBackgroundColor: BrandColors.background,
    dividerTheme: const DividerThemeData(color: BrandColors.border, space: 1, thickness: 1),
    appBarTheme: const AppBarTheme(
      backgroundColor: BrandColors.background,
      surfaceTintColor: Colors.transparent,
      foregroundColor: BrandColors.text,
      elevation: 0,
      scrolledUnderElevation: 0,
      centerTitle: true,
      titleTextStyle: TextStyle(fontFamily: 'Cairo', fontSize: 18, fontWeight: FontWeight.w800, color: BrandColors.text),
    ),
    cardTheme: const CardThemeData(
      color: BrandColors.surface,
      surfaceTintColor: Colors.transparent,
      elevation: 0,
      margin: EdgeInsets.zero,
      shape: RoundedRectangleBorder(borderRadius: radius16, side: BorderSide(color: BrandColors.border)),
    ),
    listTileTheme: const ListTileThemeData(
      iconColor: BrandColors.primary,
      titleTextStyle: TextStyle(fontFamily: 'Cairo', fontSize: 15, fontWeight: FontWeight.w600, color: BrandColors.text),
      subtitleTextStyle: TextStyle(fontFamily: 'Cairo', fontSize: 12.5, color: BrandColors.textMuted),
      shape: RoundedRectangleBorder(borderRadius: radius12),
    ),
    inputDecorationTheme: const InputDecorationTheme(
      filled: true,
      fillColor: BrandColors.surface,
      contentPadding: EdgeInsets.symmetric(horizontal: 16, vertical: 16),
      labelStyle: TextStyle(color: BrandColors.textMuted),
      hintStyle: TextStyle(color: Color(0xFF9AA8A3)),
      prefixIconColor: BrandColors.textMuted,
      suffixIconColor: BrandColors.textMuted,
      border: OutlineInputBorder(borderRadius: radius12, borderSide: BorderSide(color: BrandColors.border)),
      enabledBorder: OutlineInputBorder(borderRadius: radius12, borderSide: BorderSide(color: BrandColors.border)),
      focusedBorder: OutlineInputBorder(borderRadius: radius12, borderSide: BorderSide(color: BrandColors.primary, width: 1.6)),
      errorBorder: OutlineInputBorder(borderRadius: radius12, borderSide: BorderSide(color: BrandColors.danger)),
      focusedErrorBorder: OutlineInputBorder(borderRadius: radius12, borderSide: BorderSide(color: BrandColors.danger, width: 1.6)),
    ),
    filledButtonTheme: FilledButtonThemeData(
      style: FilledButton.styleFrom(
        minimumSize: const Size.fromHeight(54),
        backgroundColor: BrandColors.primary,
        disabledBackgroundColor: const Color(0xFFCAD6D1),
        shape: const RoundedRectangleBorder(borderRadius: radius16),
        textStyle: label,
      ),
    ),
    outlinedButtonTheme: OutlinedButtonThemeData(
      style: OutlinedButton.styleFrom(
        minimumSize: const Size.fromHeight(52),
        foregroundColor: BrandColors.primary,
        side: const BorderSide(color: BrandColors.border, width: 1.4),
        shape: const RoundedRectangleBorder(borderRadius: radius16),
        textStyle: label.copyWith(fontSize: 15),
      ),
    ),
    textButtonTheme: TextButtonThemeData(
      style: TextButton.styleFrom(
        foregroundColor: BrandColors.primary,
        textStyle: const TextStyle(fontFamily: 'Cairo', fontWeight: FontWeight.w700),
      ),
    ),
    chipTheme: const ChipThemeData(
      backgroundColor: BrandColors.surface,
      selectedColor: BrandColors.mint,
      side: BorderSide(color: BrandColors.border),
      shape: StadiumBorder(),
      labelStyle: TextStyle(fontFamily: 'Cairo', fontWeight: FontWeight.w600, color: BrandColors.text),
      checkmarkColor: BrandColors.forest,
    ),
    segmentedButtonTheme: SegmentedButtonThemeData(
      style: SegmentedButton.styleFrom(
        selectedBackgroundColor: BrandColors.mint,
        selectedForegroundColor: BrandColors.forest,
        side: const BorderSide(color: BrandColors.border),
        textStyle: const TextStyle(fontFamily: 'Cairo', fontWeight: FontWeight.w600),
      ),
    ),
    navigationBarTheme: NavigationBarThemeData(
      backgroundColor: BrandColors.surface,
      surfaceTintColor: Colors.transparent,
      indicatorColor: BrandColors.mint,
      elevation: 0,
      height: 68,
      iconTheme: WidgetStateProperty.resolveWith(
        (s) => IconThemeData(color: s.contains(WidgetState.selected) ? BrandColors.forest : BrandColors.textMuted),
      ),
      labelTextStyle: WidgetStateProperty.resolveWith(
        (s) => TextStyle(
          fontFamily: 'Cairo',
          fontSize: 12,
          fontWeight: s.contains(WidgetState.selected) ? FontWeight.w800 : FontWeight.w600,
          color: s.contains(WidgetState.selected) ? BrandColors.forest : BrandColors.textMuted,
        ),
      ),
    ),
    bottomSheetTheme: const BottomSheetThemeData(
      backgroundColor: BrandColors.surface,
      surfaceTintColor: Colors.transparent,
      showDragHandle: true,
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.vertical(top: Radius.circular(24))),
    ),
    dialogTheme: const DialogThemeData(
      backgroundColor: BrandColors.surface,
      surfaceTintColor: Colors.transparent,
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.all(Radius.circular(24))),
      titleTextStyle: TextStyle(fontFamily: 'Cairo', fontSize: 18, fontWeight: FontWeight.w800, color: BrandColors.text),
    ),
    snackBarTheme: const SnackBarThemeData(
      behavior: SnackBarBehavior.floating,
      backgroundColor: BrandColors.forest,
      contentTextStyle: TextStyle(fontFamily: 'Cairo', color: Colors.white, fontWeight: FontWeight.w600),
      shape: RoundedRectangleBorder(borderRadius: radius12),
    ),
    progressIndicatorTheme: const ProgressIndicatorThemeData(color: BrandColors.primary),
  );
  return theme.copyWith(
    textTheme: theme.textTheme.apply(bodyColor: BrandColors.text, displayColor: BrandColors.text),
  );
}
