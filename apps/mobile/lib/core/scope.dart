import 'package:flutter/material.dart';

import 'api/api_client.dart';
import 'session.dart';

/// Gives every screen the API and the session without passing them by hand.
class AppScope extends InheritedWidget {
  const AppScope({super.key, required this.api, required this.session, required super.child});

  final ApiClient api;
  final SessionController session;

  static AppScope of(BuildContext context) {
    final scope = context.dependOnInheritedWidgetOfExactType<AppScope>();
    assert(scope != null, 'AppScope missing above this widget');
    return scope!;
  }

  @override
  bool updateShouldNotify(AppScope oldWidget) => api != oldWidget.api || session != oldWidget.session;
}

void showMessage(BuildContext context, String message, {bool error = false}) {
  ScaffoldMessenger.of(context)
    ..hideCurrentSnackBar()
    ..showSnackBar(SnackBar(
      content: Text(message),
      backgroundColor: error ? const Color(0xFFB91C1C) : null,
    ));
}

/// The message to show for any failure.
String errorText(Object e) => e is ApiException ? e.message : 'حدث خطأ غير متوقع.';
