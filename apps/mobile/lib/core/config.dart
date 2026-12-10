import 'package:flutter/foundation.dart';

/// Where the app finds the Teryaq Bank API.
///
/// `--dart-define=API_URL=...` wins. Otherwise the Android emulator reaches
/// the host computer at 10.0.2.2, and iOS simulator / web use 127.0.0.1. A
/// real phone needs the computer's LAN address passed as API_URL.
String apiBaseUrl() {
  const fromEnv = String.fromEnvironment('API_URL');
  if (fromEnv.isNotEmpty) return fromEnv;
  if (!kIsWeb && defaultTargetPlatform == TargetPlatform.android) {
    return 'http://10.0.2.2:8200/api/v1';
  }
  return 'http://127.0.0.1:8200/api/v1';
}
