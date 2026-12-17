import 'package:app_links/app_links.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';

import 'app.dart';
import 'core/api/api_client.dart';
import 'core/config.dart';
import 'core/pay_link.dart';
import 'core/token_store.dart';

void main() {
  WidgetsFlutterBinding.ensureInitialized();
  final opened = kIsWeb ? PayLink.fromAddress(Uri.base) : null;
  runApp(
    TeryaqBankApp(
      api: ApiClient(baseUrl: apiBaseUrl(), tokens: SecureTokenStore()),
      // On phones: teryaqpay:// and https://…/t/… links, the first one
      // included, whether opened or touched (NFC). On the web: the address.
      links: !kIsWeb ? AppLinks().uriLinkStream : (opened == null ? null : Stream.value(opened)),
    ),
  );
}
