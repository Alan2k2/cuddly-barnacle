import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:http/http.dart' as http;

typedef Json = Map<String, dynamic>;

const ink = Color(0xff142520);
const forest = Color(0xff16634a);
const background = Color(0xfff5f7f4);
const configuredApi = String.fromEnvironment('ERP_API_URL');

void main() => runApp(const Atlas());

class Atlas extends StatelessWidget {
  const Atlas({super.key});

  @override
  Widget build(BuildContext context) => MaterialApp(
    title: 'Atlas ERP',
    debugShowCheckedModeBanner: false,
    theme: ThemeData(
      colorScheme: ColorScheme.fromSeed(seedColor: forest),
      scaffoldBackgroundColor: background,
      inputDecorationTheme: const InputDecorationTheme(
        border: OutlineInputBorder(),
        filled: true,
        fillColor: Colors.white,
      ),
      cardTheme: const CardThemeData(color: Colors.white, elevation: 0),
    ),
    home: const Workspace(),
  );
}

class Api {
  const Api(this.base, this.key);
  final String base;
  final String key;

  Future<Json> request(String method, String path, [Json? body]) async {
    final client = http.Client();
    try {
      final request = http.Request(method, Uri.parse('$base/api/$path'))
        ..followRedirects = false
        ..headers.addAll({
          'Accept': 'application/json',
          'Authorization': 'Bearer $key',
          if (body != null) 'Content-Type': 'application/json',
        });
      if (body != null) request.body = jsonEncode(body);
      final response = await http.Response.fromStream(
        await client.send(request).timeout(const Duration(seconds: 15)),
      ).timeout(const Duration(seconds: 15));
      final data = jsonDecode(response.body) as Json;
      if (response.statusCode >= 400) {
        throw Exception(data['message'] ?? 'Request failed.');
      }
      return data;
    } on FormatException {
      throw Exception('The server returned an unreadable response.');
    } finally {
      client.close();
    }
  }
}

class Workspace extends StatefulWidget {
  const Workspace({super.key});

  @override
  State<Workspace> createState() => _WorkspaceState();
}

class _WorkspaceState extends State<Workspace> {
  final endpoint = TextEditingController(text: configuredApi);
  final accessKey = TextEditingController();
  Api? api;
  Json types = {};
  List<dynamic> rows = [];
  String? section;
  String? error;
  int page = 1;
  int lastPage = 1;
  bool busy = false;
  bool get ledger => section == 'ledger';
  bool get stock => section == 'stock-balances';

  @override
  void dispose() {
    endpoint.dispose();
    accessKey.dispose();
    super.dispose();
  }

  Future<void> run(Future<void> Function() action) async {
    if (busy) return;
    setState(() {
      busy = true;
      error = null;
    });
    try {
      await action();
    } catch (e) {
      if (mounted)
        setState(() => error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Future<Json> fetch(Api client, String? type, int page) {
    if (type == 'ledger' || type == 'stock-balances') {
      return client.request('GET', '$type?page=$page');
    }
    return client.request(
      'GET',
      'documents?page=$page${type == null ? '' : '&type=${Uri.encodeQueryComponent(type)}'}',
    );
  }

  void showRows(Json data, String? type) {
    setState(() {
      section = type;
      rows = data['data'] as List<dynamic>;
      page = data['current_page'] as int;
      lastPage = data['last_page'] as int;
    });
  }

  Future<void> connect() => run(() async {
    final base = endpoint.text.trim().replaceFirst(RegExp(r'/+$'), '');
    final uri = Uri.tryParse(base);
    if (uri == null ||
        !uri.hasAuthority ||
        uri.userInfo.isNotEmpty ||
        !['https', 'http'].contains(uri.scheme) ||
        (uri.scheme == 'http' &&
            !['localhost', '127.0.0.1'].contains(uri.host)) ||
        uri.hasQuery ||
        uri.hasFragment ||
        uri.path.isNotEmpty) {
      throw Exception(
        'Use an HTTPS server origin or an HTTP localhost address.',
      );
    }
    if (accessKey.text.trim().isEmpty)
      throw Exception('Enter the workspace access key.');
    final client = Api(base, accessKey.text.trim());
    final catalog = await client.request('GET', 'types');
    final data = await fetch(client, null, 1);
    if (!mounted) return;
    accessKey.clear();
    setState(() {
      api = client;
      types = catalog;
    });
    showRows(data, null);
  });

  Future<void> load(String? type, [int target = 1]) => run(() async {
    final data = await fetch(api!, type, target);
    if (mounted) showRows(data, type);
  });

  Future<void> openEditor(String type, [Json? record]) async {
    final definition = types[type] as Json;
    final value = await showDialog<Json>(
      context: context,
      builder: (context) =>
          DocumentEditor(definition: definition, record: record),
    );
    if (value == null || !mounted) return;
    await run(() async {
      if (record == null) {
        await api!.request('POST', 'types/$type/documents', value);
      } else {
        await api!.request('PUT', 'documents/${record['id']}', value);
      }
      final data = await fetch(api!, section, record == null ? 1 : page);
      if (mounted) showRows(data, section);
    });
  }

  Future<void> transition(Json record, String action) async {
    if (action == 'cancel' || action == 'submit') {
      final confirmed = await showDialog<bool>(
        context: context,
        builder: (context) => AlertDialog(
          title: Text(
            action == 'cancel' ? 'Cancel document?' : 'Submit document?',
          ),
          content: Text(
            action == 'cancel'
                ? 'Cancelling ${record['number']} will reverse any ledger postings.'
                : 'Submitting ${record['number']} will lock it for editing.',
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(context, false),
              child: const Text('Back'),
            ),
            FilledButton(
              onPressed: () => Navigator.pop(context, true),
              child: const Text('Confirm'),
            ),
          ],
        ),
      );
      if (confirmed != true || !mounted) return;
    }
    await run(() async {
      await api!.request('POST', 'documents/${record['id']}/$action');
      final data = await fetch(api!, section, action == 'amend' ? 1 : page);
      if (mounted) showRows(data, section);
    });
  }

  Widget brand() => const Row(
    mainAxisSize: MainAxisSize.min,
    children: [
      Icon(Icons.layers_rounded, color: Color(0xffa8e1c4), size: 30),
      SizedBox(width: 10),
      Text(
        'Atlas ERP',
        style: TextStyle(
          color: Colors.white,
          fontWeight: FontWeight.w700,
          fontSize: 22,
        ),
      ),
    ],
  );

  Widget navigation({required bool drawer}) => Material(
    color: ink,
    child: ListView(
      padding: const EdgeInsets.fromLTRB(16, 24, 16, 16),
      children: [
        Padding(
          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 12),
          child: brand(),
        ),
        const SizedBox(height: 18),
        navItem(null, 'All documents', Icons.dashboard_outlined, drawer),
        navItem(
          'ledger',
          'General ledger',
          Icons.account_balance_outlined,
          drawer,
        ),
        navItem(
          'stock-balances',
          'Stock balances',
          Icons.inventory_2_outlined,
          drawer,
        ),
        const Divider(color: Colors.white24, height: 32),
        for (final entry in types.entries)
          navItem(
            entry.key,
            entry.value['module'] as String,
            Icons.folder_outlined,
            drawer,
          ),
      ],
    ),
  );

  Widget navItem(String? value, String label, IconData icon, bool drawer) =>
      ListTile(
        dense: true,
        selected: section == value,
        selectedTileColor: const Color(0xff2a453a),
        textColor: const Color(0xffc3d1c9),
        iconColor: const Color(0xffc3d1c9),
        selectedColor: Colors.white,
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(8)),
        leading: Icon(icon, size: 20),
        title: Text(label),
        enabled: !busy,
        onTap: () {
          if (drawer) Navigator.pop(context);
          load(value);
        },
      );

  Widget errorMessage() => Padding(
    padding: const EdgeInsets.only(bottom: 14),
    child: Semantics(
      liveRegion: true,
      child: Text(
        error!,
        style: TextStyle(color: Theme.of(context).colorScheme.error),
      ),
    ),
  );

  Widget connectScreen() => Scaffold(
    backgroundColor: ink,
    body: Center(
      child: SingleChildScrollView(
        padding: const EdgeInsets.all(20),
        child: ConstrainedBox(
          constraints: const BoxConstraints(maxWidth: 460),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              brand(),
              const SizedBox(height: 22),
              Card(
                child: Padding(
                  padding: const EdgeInsets.all(24),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      Text(
                        'Connect to your workspace',
                        style: Theme.of(context).textTheme.headlineSmall,
                      ),
                      const SizedBox(height: 22),
                      TextField(
                        controller: endpoint,
                        keyboardType: TextInputType.url,
                        decoration: const InputDecoration(
                          labelText: 'API server address',
                        ),
                      ),
                      const SizedBox(height: 12),
                      TextField(
                        controller: accessKey,
                        obscureText: true,
                        onSubmitted: (_) => connect(),
                        decoration: const InputDecoration(
                          labelText: 'Workspace access key',
                        ),
                      ),
                      const SizedBox(height: 16),
                      if (error != null) errorMessage(),
                      FilledButton(
                        onPressed: busy ? null : connect,
                        child: Text(busy ? 'Connecting…' : 'Connect'),
                      ),
                    ],
                  ),
                ),
              ),
            ],
          ),
        ),
      ),
    ),
  );

  @override
  Widget build(BuildContext context) {
    if (api == null) return connectScreen();
    final wide = MediaQuery.sizeOf(context).width >= 850;
    final label = switch (section) {
      'ledger' => 'General ledger',
      'stock-balances' => 'Stock balances',
      _ => types[section]?['label'] ?? 'All documents',
    };
    return Scaffold(
      appBar: wide ? null : AppBar(title: const Text('Atlas ERP')),
      drawer: wide ? null : Drawer(child: navigation(drawer: true)),
      body: Row(
        children: [
          if (wide) SizedBox(width: 235, child: navigation(drawer: false)),
          Expanded(
            child: SafeArea(
              child: Column(
                children: [
                  if (busy) const LinearProgressIndicator(),
                  Expanded(
                    child: ListView(
                      padding: const EdgeInsets.symmetric(
                        horizontal: 22,
                        vertical: 26,
                      ),
                      children: [
                        Wrap(
                          spacing: 14,
                          runSpacing: 10,
                          crossAxisAlignment: WrapCrossAlignment.center,
                          alignment: WrapAlignment.spaceBetween,
                          children: [
                            Text(
                              label,
                              style: Theme.of(context).textTheme.headlineMedium,
                            ),
                            if (!ledger && !stock && section != null)
                              FilledButton.icon(
                                onPressed: busy
                                    ? null
                                    : () => openEditor(section!),
                                icon: const Icon(Icons.add),
                                label: const Text('New draft'),
                              ),
                            if (section == null)
                              PopupMenuButton<String>(
                                enabled: !busy,
                                tooltip: 'New draft',
                                icon: const Icon(Icons.add_circle_outline),
                                onSelected: (type) => openEditor(type),
                                itemBuilder: (context) => [
                                  for (final type in types.entries)
                                    PopupMenuItem(
                                      value: type.key,
                                      child: Text(
                                        type.value['label'] as String,
                                      ),
                                    ),
                                ],
                              ),
                          ],
                        ),
                        const SizedBox(height: 18),
                        if (error != null) errorMessage(),
                        Card(
                          clipBehavior: Clip.antiAlias,
                          child: rows.isEmpty
                              ? Padding(
                                  padding: const EdgeInsets.all(28),
                                  child: Text(switch (section) {
                                    'ledger' => 'No ledger entries yet.',
                                    'stock-balances' =>
                                      'No warehouse balances yet.',
                                    _ =>
                                      'No documents yet. Create a draft to get started.',
                                  }),
                                )
                              : Column(
                                  children: [
                                    for (var i = 0; i < rows.length; i++) ...[
                                      if (i > 0) const Divider(height: 1),
                                      switch (section) {
                                        'ledger' => ledgerRow(rows[i] as Json),
                                        'stock-balances' => stockRow(
                                          rows[i] as Json,
                                        ),
                                        _ => documentRow(rows[i] as Json),
                                      },
                                    ],
                                  ],
                                ),
                        ),
                        if (lastPage > 1)
                          Row(
                            mainAxisAlignment: MainAxisAlignment.end,
                            children: [
                              IconButton(
                                tooltip: 'Previous page',
                                onPressed: busy || page <= 1
                                    ? null
                                    : () => load(section, page - 1),
                                icon: const Icon(Icons.chevron_left),
                              ),
                              Text('$page / $lastPage'),
                              IconButton(
                                tooltip: 'Next page',
                                onPressed: busy || page >= lastPage
                                    ? null
                                    : () => load(section, page + 1),
                                icon: const Icon(Icons.chevron_right),
                              ),
                            ],
                          ),
                      ],
                    ),
                  ),
                ],
              ),
            ),
          ),
        ],
      ),
    );
  }

  Widget stockRow(Json item) => ListTile(
    title: Text(item['sku'] as String),
    subtitle: Text(item['warehouse'] as String),
    trailing: Text('${item['quantity']} on hand'),
  );

  Widget ledgerRow(Json item) {
    final cents = item['amount_cents'] as int;
    final amount =
        '${cents.abs() ~/ 100}.${(cents.abs() % 100).toString().padLeft(2, '0')}';
    return ListTile(
      title: Text(item['account'] as String),
      subtitle: Text(
        '${item['number']}${item['reverses_id'] == null ? '' : ' · Reversal'}',
      ),
      trailing: Text('${cents >= 0 ? 'Debit' : 'Credit'} $amount'),
    );
  }

  Widget documentRow(Json item) {
    final status = item['docstatus'] as int;
    final type = item['type'] as String;
    return ListTile(
      title: Text(item['title'] as String),
      subtitle: Text(
        '${item['number']} · ${['Draft', 'Submitted', 'Cancelled'][status]}',
      ),
      onTap: busy
          ? null
          : () => showDialog<void>(
              context: context,
              builder: (context) => AlertDialog(
                title: Text(item['title'] as String),
                content: Text(
                  [
                    item['number'],
                    for (final entry in (item['custom_data'] as Json).entries)
                      '${types[type]?['fields']?[entry.key]?['label'] ?? entry.key}: ${entry.value}',
                  ].join('\n'),
                ),
                actions: [
                  TextButton(
                    onPressed: () => Navigator.pop(context),
                    child: const Text('Close'),
                  ),
                ],
              ),
            ),
      trailing: PopupMenuButton<String>(
        enabled: !busy,
        tooltip: 'Document actions',
        onSelected: (action) {
          if (action == 'edit') {
            openEditor(type, item);
          } else {
            transition(item, action);
          }
        },
        itemBuilder: (context) => [
          if (status == 0)
            const PopupMenuItem(value: 'edit', child: Text('Edit draft')),
          if (status == 0)
            const PopupMenuItem(value: 'submit', child: Text('Submit')),
          if (status == 1)
            const PopupMenuItem(
              value: 'cancel',
              child: Text('Cancel document'),
            ),
          if (status == 2)
            const PopupMenuItem(
              value: 'amend',
              child: Text('Create amendment'),
            ),
        ],
      ),
    );
  }
}

class DocumentEditor extends StatefulWidget {
  const DocumentEditor({super.key, required this.definition, this.record});
  final Json definition;
  final Json? record;

  @override
  State<DocumentEditor> createState() => _DocumentEditorState();
}

class _DocumentEditorState extends State<DocumentEditor> {
  final form = GlobalKey<FormState>();
  late final title = TextEditingController(
    text: widget.record?['title'] as String?,
  );
  late final fields = widget.definition['fields'] as Json;
  late final controllers = {
    for (final key in fields.keys)
      key: TextEditingController(
        text: widget.record?['custom_data']?[key]?.toString(),
      ),
  };

  @override
  void dispose() {
    title.dispose();
    for (final controller in controllers.values) {
      controller.dispose();
    }
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => AlertDialog(
    title: Text(widget.definition['label'] as String),
    content: SizedBox(
      width: 420,
      child: Form(
        key: form,
        child: SingleChildScrollView(
          child: Column(
            children: [
              TextFormField(
                controller: title,
                maxLength: 160,
                decoration: const InputDecoration(labelText: 'Title'),
                validator: (value) =>
                    value!.trim().isEmpty ? 'Enter a title.' : null,
              ),
              for (final entry in fields.entries)
                Padding(
                  padding: const EdgeInsets.only(top: 10),
                  child: TextFormField(
                    controller: controllers[entry.key],
                    maxLength: switch (entry.value['type']) {
                      'integer' => 12,
                      'code' => 64,
                      _ => 160,
                    },
                    decoration: InputDecoration(
                      labelText: entry.value['label'] as String,
                    ),
                    keyboardType: entry.value['type'] == 'integer'
                        ? TextInputType.number
                        : TextInputType.text,
                    validator: (value) {
                      final input = value!.trim();
                      if (input.isEmpty && entry.value['required'] == true)
                        return 'This field is required.';
                      if (entry.value['type'] == 'code' &&
                          !RegExp(
                            r'^[A-Za-z0-9][A-Za-z0-9._-]*$',
                          ).hasMatch(input)) {
                        return 'Use letters, numbers, periods, underscores, or hyphens.';
                      }
                      if (entry.value['type'] == 'integer') {
                        final number = int.tryParse(input);
                        if (number == null ||
                            number < 1 ||
                            number > 100000000000) {
                          return 'Enter a whole number from 1 to 100,000,000,000.';
                        }
                      }
                      return null;
                    },
                  ),
                ),
            ],
          ),
        ),
      ),
    ),
    actions: [
      TextButton(
        onPressed: () => Navigator.pop(context),
        child: const Text('Back'),
      ),
      FilledButton(
        onPressed: () {
          if (!form.currentState!.validate()) return;
          Navigator.pop(context, {
            'title': title.text.trim(),
            'custom_data': {
              for (final field in controllers.entries)
                field.key: fields[field.key]['type'] == 'integer'
                    ? int.parse(field.value.text.trim())
                    : field.value.text.trim(),
            },
          });
        },
        child: const Text('Save draft'),
      ),
    ],
  );
}
