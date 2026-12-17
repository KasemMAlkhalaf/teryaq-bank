import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';

/// What this phone can do with NFC right now.
enum NfcState {
  /// No NFC chip, an iPhone, or a browser: the QR code does the job.
  none,

  /// There is a chip, switched off in the phone's settings.
  off,

  /// Reads and writes tags, but can't act as one.
  tagsOnly,

  /// Can also act as a tag, for "receive by touch".
  full,
}

/// Why writing a tag failed, in words for the shop owner.
String nfcWriteError(String code) => switch (code) {
  'off' => 'شغّل NFC من إعدادات الموبايل ثم أعد المحاولة.',
  'read_only' => 'هذه اللصاقة مقفلة ولا يمكن الكتابة عليها. استعمل لصاقة جديدة.',
  'too_small' => 'ذاكرة اللصاقة صغيرة. استعمل لصاقة NTAG213 أو أكبر.',
  'unsupported' => 'هذا النوع من اللصاقات غير مدعوم. استعمل لصاقة NTAG213.',
  'not_locked' => 'كُتبت اللصاقة لكنها لم تُقفل. يمكنك استعمالها أو إعادة المحاولة.',
  _ => 'ابتعد الموبايل قبل انتهاء الكتابة. ثبّته على اللصاقة وأعد المحاولة.',
};

/// The Android side is in MainActivity.kt. Links on touched tags don't come
/// through here: they arrive like any opened link (app.dart).
class Nfc {
  const Nfc();

  /// Replaced in tests.
  static Nfc instance = const Nfc();

  static const _channel = MethodChannel('teryaq/nfc');

  Future<NfcState> state() async {
    if (kIsWeb || defaultTargetPlatform != TargetPlatform.android) return NfcState.none;
    try {
      final s = (await _channel.invokeMapMethod<String, bool>('state'))!;
      if (s['present'] != true) return NfcState.none;
      if (s['enabled'] != true) return NfcState.off;
      return s['share'] == true ? NfcState.full : NfcState.tagsOnly;
    } on MissingPluginException {
      return NfcState.none;
    }
  }

  Future<void> openSettings() => _channel.invokeMethod('settings');

  /// Until [stopShare], a phone touching this one opens [url].
  Future<void> share(String url) => _channel.invokeMethod('share', {'url': url});
  Future<void> stopShare() => _channel.invokeMethod('stopShare');

  /// Waits for a tag and writes it. Throws a [PlatformException] whose code
  /// [nfcWriteError] explains. [lock] can't be undone.
  Future<void> writeTag(String url, {required bool lock}) => _channel.invokeMethod('write', {'url': url, 'lock': lock});
  Future<void> stopWriting() => _channel.invokeMethod('stopWrite');
}
