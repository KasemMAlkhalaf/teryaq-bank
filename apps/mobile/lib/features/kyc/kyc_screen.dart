import 'package:flutter/material.dart';
import 'package:image_picker/image_picker.dart';

import '../../core/api/api_client.dart';
import '../../core/api/models.dart';
import '../../core/money.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';
import '../../widgets/common.dart';

/// Identity verification (level 2): document details and three photos.
class KycScreen extends StatefulWidget {
  const KycScreen({super.key, this.picker});

  /// Tests pass a fake that returns ready-made photos.
  final Future<Upload?> Function(String kind)? picker;

  @override
  State<KycScreen> createState() => _KycScreenState();
}

class _KycScreenState extends State<KycScreen> {
  late Future<KycStatus> _status = AppScope.of(context).api.kyc();
  String _idType = 'national_id';
  final _number = TextEditingController();
  final _name = TextEditingController();
  DateTime? _birth;
  final _photos = <String, Upload>{};
  bool _busy = false;
  ApiException? _error;

  @override
  void dispose() {
    _number.dispose();
    _name.dispose();
    super.dispose();
  }

  Future<void> _pick(String kind) async {
    final Upload? photo;
    if (widget.picker != null) {
      photo = await widget.picker!(kind);
    } else {
      final file = await ImagePicker().pickImage(
        source: kind == 'selfie' ? ImageSource.camera : ImageSource.gallery,
        maxWidth: 2000,
        imageQuality: 85,
      );
      photo = file == null ? null : Upload(await file.readAsBytes(), file.name);
    }
    if (photo != null) setState(() => _photos[kind] = photo!);
  }

  Future<void> _submit() async {
    final needsBack = _idType == 'national_id';
    if (_birth == null || !_photos.containsKey('front') || !_photos.containsKey('selfie') || (needsBack && !_photos.containsKey('back'))) {
      setState(() { _error = const ApiException(422, 'form', 'أكمل التاريخ والصور المطلوبة.'); });
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    final api = AppScope.of(context).api;
    try {
      final d = _birth!;
      await api.submitKyc(
        idType: _idType,
        idNumber: westernDigits(_number.text.trim()),
        fullName: _name.text.trim(),
        birthDate: '${d.year}-${d.month.toString().padLeft(2, '0')}-${d.day.toString().padLeft(2, '0')}',
        front: _photos['front']!,
        back: needsBack ? _photos['back'] : null,
        selfie: _photos['selfie']!,
      );
      if (!mounted) return;
      showMessage(context, 'استلمنا وثائقك وسنراجعها قريباً.');
      setState(() { _status = api.kyc(); });
    } on ApiException catch (e) {
      setState(() => _error = e);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: const Text('توثيق الهوية')),
    body: FutureBuilder<KycStatus>(
      future: _status,
      builder: (context, snap) {
        if (!snap.hasData) return Center(child: snap.hasError ? Text(errorText(snap.error!)) : const CircularProgressIndicator());
        final s = snap.data!;
        return ListView(
          padding: const EdgeInsets.all(20),
          children: [
            Card(
              child: ListTile(
                leading: Icon(s.level >= 2 ? Icons.verified : Icons.verified_outlined, color: BrandColors.primary),
                title: Text('مستواك الحالي: ${s.label}', style: const TextStyle(fontWeight: FontWeight.w700)),
                subtitle: s.nextLimits != null && s.level < 2
                    ? Text('بعد التوثيق: حتى ${Money.format(s.nextLimits!.dailyOut)} يومياً')
                    : null,
              ),
            ),
            const SizedBox(height: 16),
            if (s.level >= 2)
              const Banner2(text: 'هويتك موثّقة. شكراً لك.', icon: Icons.check_circle_outline)
            else if (s.pending)
              const Banner2(text: 'وثائقك قيد المراجعة. سنبلغك بالنتيجة.', icon: Icons.hourglass_top)
            else ...[
              if (s.submissionStatus == 'rejected') ...[
                Banner2(text: 'رُفض الطلب السابق: ${s.rejectionReason ?? ''}', danger: true),
                const SizedBox(height: 12),
              ],
              SegmentedButton<String>(
                segments: const [
                  ButtonSegment(value: 'national_id', label: Text('البطاقة الشخصية')),
                  ButtonSegment(value: 'passport', label: Text('جواز السفر')),
                ],
                selected: {_idType},
                onSelectionChanged: (v) => setState(() => _idType = v.first),
              ),
              const SizedBox(height: 12),
              TextField(controller: _number, keyboardType: TextInputType.text, textDirection: TextDirection.ltr, decoration: InputDecoration(labelText: 'رقم الوثيقة', errorText: _error?.field('id_number'))),
              const SizedBox(height: 12),
              TextField(controller: _name, decoration: InputDecoration(labelText: 'الاسم كما في الوثيقة', errorText: _error?.field('full_name'))),
              const SizedBox(height: 12),
              OutlinedButton.icon(
                icon: const Icon(Icons.cake_outlined),
                label: Text(_birth == null ? 'تاريخ الميلاد' : '${_birth!.year}/${_birth!.month}/${_birth!.day}'),
                onPressed: () async {
                  final d = await showDatePicker(context: context, firstDate: DateTime(1920), lastDate: DateTime.now().subtract(const Duration(days: 365 * 18)), initialDate: DateTime(1995));
                  if (d != null) setState(() => _birth = d);
                },
              ),
              if (_error?.field('birth_date') != null) Text(_error!.field('birth_date')!, style: const TextStyle(color: BrandColors.danger)),
              const SizedBox(height: 16),
              for (final (kind, label) in [
                ('front', 'صورة وجه الوثيقة'),
                if (_idType == 'national_id') ('back', 'صورة ظهر البطاقة'),
                ('selfie', 'صورة شخصية وأنت تحمل الوثيقة'),
              ])
                Padding(
                  padding: const EdgeInsets.only(bottom: 8),
                  child: Card(
                    child: ListTile(
                      key: ValueKey('photo-$kind'),
                      leading: Icon(_photos.containsKey(kind) ? Icons.check_circle : Icons.add_a_photo_outlined, color: _photos.containsKey(kind) ? BrandColors.incoming : BrandColors.primary),
                      title: Text(label),
                      subtitle: _error?.field(kind) != null ? Text(_error!.field(kind)!, style: const TextStyle(color: BrandColors.danger)) : null,
                      onTap: () => _pick(kind),
                    ),
                  ),
                ),
              if (_error != null && _error!.details == null) Padding(padding: const EdgeInsets.only(top: 8), child: Banner2(text: _error!.message, danger: true)),
              const SizedBox(height: 16),
              FilledButton(key: const ValueKey('submit-kyc'), onPressed: _busy ? null : _submit, child: const Text('إرسال للمراجعة')),
              const SizedBox(height: 8),
              const Text('صورك محفوظة بشكل خاص ولا يراها إلا فريق الامتثال.', textAlign: TextAlign.center, style: TextStyle(color: BrandColors.textMuted, fontSize: 12)),
            ],
          ],
        );
      },
    ),
  );
}
