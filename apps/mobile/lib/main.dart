import 'package:app_links/app_links.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';

import 'app.dart';
import 'core/api/api_client.dart';
import 'core/config.dart';
import 'core/token_store.dart';

void main() {
  WidgetsFlutterBinding.ensureInitialized();
  runApp(
    TeryaqBankApp(
      api: ApiClient(baseUrl: apiBaseUrl(), tokens: SecureTokenStore()),
      // teryaqpay:// links (the first one included) on phones.
      links: kIsWeb ? null : AppLinks().uriLinkStream,
    ),
  );
}
