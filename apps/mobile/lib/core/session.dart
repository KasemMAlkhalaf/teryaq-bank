import 'package:flutter/foundation.dart';

import 'api/api_client.dart';
import 'api/models.dart';

/// Who is signed in. Signing in is two steps (password, then SMS code);
/// the challenge between them lives only in memory.
class SessionController extends ChangeNotifier {
  SessionController(this.api) {
    api.onSignedOut = _droppedByServer;
  }

  final ApiClient api;

  User? _user;
  User? get user => _user;
  bool get signedIn => _user != null;

  bool _restoring = true;
  bool get restoring => _restoring;

  /// Bumped after every money movement; balance and statement listen to it.
  final ValueNotifier<int> walletVersion = ValueNotifier(0);
  void walletChanged() => walletVersion.value++;

  /// On launch: a stored token is checked with the server. Expired or
  /// revoked tokens are dropped; a network failure keeps it for next time.
  Future<void> restore() async {
    try {
      if (await api.hasToken()) _user = await api.me();
    } on ApiException catch (e) {
      if (e.status == 401 || e.status == 403) await api.forgetToken();
    } finally {
      _restoring = false;
      notifyListeners();
    }
  }

  Future<Challenge> login(String phone, String password) => api.login(phone: phone, password: password);

  Future<Challenge> register(String name, String phone, String password) =>
      api.register(name: name, phone: phone, password: password);

  Future<User> verify(String challengeId, String code) async => _set(await api.verifyLogin(challengeId, code));

  Future<User> refresh() async => _set(await api.me());

  Future<void> logout({bool everywhere = false}) async {
    try {
      await api.logout(everywhere: everywhere);
    } on ApiException {
      // Signed out on this phone either way.
    }
    _user = null;
    notifyListeners();
  }

  void _droppedByServer() {
    if (_user == null) return;
    _user = null;
    notifyListeners();
  }

  User _set(User user) {
    _user = user;
    notifyListeners();
    return user;
  }

  @override
  void dispose() {
    walletVersion.dispose();
    super.dispose();
  }
}
