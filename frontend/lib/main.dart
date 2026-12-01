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
  String workspaceName = 'Atlas ERP';
  List<String> featuredModules = [];
  List<dynamic> rows = [];
  String? section;
  String? error;
  int page = 1;
  int lastPage = 1;
  bool busy = false;
  static const financialReports = {
    'profit-loss': 'Profit and loss',
    'balance-sheet': 'Balance sheet',
    'cash-activity': 'Cash activity',
    'receivables': 'Receivables aging',
    'payables': 'Payables aging',
  };
  final reportFilters = <String, Map<String, String>>{};
  static const periodReports = {'profit-loss', 'cash-activity'};
  Json? balanceTotals;
  List<dynamic> reportTotals = [];
  String? reportPeriod;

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
    if (type == 'trial-balance') return client.request('GET', 'trial-balance');
    if (type != null && financialReports.containsKey(type)) {
      final query = Uri(
        queryParameters: {'page': '$page', ...?reportFilters[type]},
      );
      return client.request('GET', 'reports/$type?${query.query}');
    }
    if (type == 'ledger' ||
        type == 'stock-balances' ||
        type == 'stock-ledger' ||
        type == 'reorder-alerts') {
      final query = Uri(
        queryParameters: {'page': '$page', ...?reportFilters[type]},
      );
      return client.request('GET', '$type?${query.query}');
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
      page = data['current_page'] as int? ?? 1;
      lastPage = data['last_page'] as int? ?? 1;
      balanceTotals = type == 'trial-balance' ? data : null;
      reportTotals = data['totals'] as List<dynamic>? ?? [];
      reportPeriod = switch ((data['from'], data['as_of'])) {
        (final String from, final String end) => '$from to $end',
        (_, final String end) => 'As of $end',
        _ => null,
      };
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
    final workspace = await client.request('GET', 'workspace');
    final data = await fetch(client, null, 1);
    if (!mounted) return;
    accessKey.clear();
    setState(() {
      api = client;
      types = catalog;
      workspaceName = workspace['name'] as String;
      featuredModules = (workspace['profile']['modules'] as List)
          .cast<String>();
    });
    showRows(data, null);
  });

  Future<void> load(String? type, [int target = 1]) => run(() async {
    final data = await fetch(api!, type, target);
    if (mounted) showRows(data, type);
  });

  Future<void> chooseReportDate(String report) async {
    final today = DateTime.now();
    final firstDate = DateTime(1900);
    final lastDate = DateTime(2200);
    final Map<String, String> selected;
    String iso(DateTime date) => date.toIso8601String().substring(0, 10);

    if (periodReports.contains(report)) {
      final range = await showDateRangePicker(
        context: context,
        firstDate: firstDate,
        lastDate: lastDate,
        initialDateRange: DateTimeRange(
          start: DateTime(today.year),
          end: today,
        ),
      );
      if (range == null || !mounted) return;
      selected = {'from': iso(range.start), 'as_of': iso(range.end)};
    } else {
      final date = await showDatePicker(
        context: context,
        initialDate: today,
        firstDate: firstDate,
        lastDate: lastDate,
      );
      if (date == null || !mounted) return;
      selected = {'as_of': iso(date)};
    }

    await run(() async {
      final query = Uri(queryParameters: selected);
      final data = await api!.request('GET', 'reports/$report?${query.query}');
      if (!mounted) return;
      reportFilters[report] = selected;
      showRows(data, report);
    });
  }

  Future<void> filterStockLedger() async {
    final filters = {...?reportFilters['stock-ledger']};
    final selected = await showDialog<Map<String, String>>(
      context: context,
      builder: (context) => AlertDialog(
        title: const Text('Filter stock ledger'),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            for (final (key, label) in [
              ('sku', 'Item SKU'),
              ('warehouse', 'Warehouse code'),
            ])
              TextFormField(
                initialValue: filters[key],
                maxLength: 64,
                decoration: InputDecoration(labelText: label),
                onChanged: (value) => filters[key] = value.trim(),
              ),
          ],
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(context),
            child: const Text('Cancel'),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(context, filters),
            child: const Text('Apply filters'),
          ),
        ],
      ),
    );
    if (selected == null || !mounted) return;

    await run(() async {
      final query = Uri(queryParameters: selected);
      final data = await api!.request('GET', 'stock-ledger?${query.query}');
      if (!mounted) return;
      reportFilters['stock-ledger'] = selected;
      showRows(data, 'stock-ledger');
    });
  }

  Future<void> openEditor(String type, [Json? record]) async {
    final definition = types[type] as Json;
    final value = await showDialog<Json>(
      context: context,
      builder: (context) =>
          DocumentEditor(definition: definition, record: record, api: api!),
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

  Widget brand() => Row(
    mainAxisSize: MainAxisSize.min,
    children: [
      const Icon(Icons.layers_rounded, color: Color(0xffa8e1c4), size: 30),
      const SizedBox(width: 10),
      Flexible(
        child: Text(
          workspaceName,
          maxLines: 2,
          overflow: TextOverflow.ellipsis,
          style: const TextStyle(
            color: Colors.white,
            fontWeight: FontWeight.w700,
            fontSize: 22,
          ),
        ),
      ),
    ],
  );

  Map<String, List<MapEntry<String, dynamic>>> get modules {
    final groups = <String, List<MapEntry<String, dynamic>>>{};
    for (final type in types.entries) {
      final module = type.value['module'] as String;
      groups.putIfAbsent(module, () => []).add(type);
    }
    return {
      for (final module in featuredModules)
        if (groups.containsKey(module)) module: groups[module]!,
      ...groups,
    };
  }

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
        navItem('trial-balance', 'Trial balance', Icons.balance, drawer),
        navItem(
          'stock-balances',
          'Stock balances',
          Icons.inventory_2_outlined,
          drawer,
        ),
        navItem('stock-ledger', 'Stock ledger', Icons.swap_horiz, drawer),
        navItem(
          'reorder-alerts',
          'Reorder alerts',
          Icons.warning_amber_outlined,
          drawer,
        ),
        ExpansionTile(
          key: const PageStorageKey('financial-reports'),
          title: const Text('Financial reports'),
          leading: const Icon(Icons.bar_chart, size: 20),
          dense: true,
          textColor: Colors.white,
          collapsedTextColor: const Color(0xffc3d1c9),
          iconColor: Colors.white,
          collapsedIconColor: const Color(0xffc3d1c9),
          childrenPadding: const EdgeInsets.only(left: 12),
          children: [
            for (final entry in financialReports.entries)
              navItem(
                entry.key,
                entry.value,
                Icons.description_outlined,
                drawer,
              ),
          ],
        ),
        const Divider(color: Colors.white24, height: 32),
        for (final group in modules.entries)
          if (group.value.length == 1)
            navItem(
              group.value.single.key,
              group.key,
              Icons.folder_outlined,
              drawer,
            )
          else
            ExpansionTile(
              key: PageStorageKey(group.key),
              initiallyExpanded: group.value.any(
                (entry) => entry.key == section,
              ),
              dense: true,
              leading: const Icon(Icons.folder_outlined, size: 20),
              title: Text(group.key),
              textColor: Colors.white,
              collapsedTextColor: const Color(0xffc3d1c9),
              iconColor: Colors.white,
              collapsedIconColor: const Color(0xffc3d1c9),
              shape: const Border(),
              collapsedShape: const Border(),
              childrenPadding: const EdgeInsets.only(left: 12),
              children: [
                for (final entry in group.value)
                  navItem(
                    entry.key,
                    entry.value['label'] as String,
                    Icons.description_outlined,
                    drawer,
                  ),
              ],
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
      'trial-balance' => 'Trial balance',
      'stock-ledger' => 'Stock ledger',
      'reorder-alerts' => 'Reorder alerts',
      _ =>
        financialReports[section] ??
            types[section]?['label'] ??
            'All documents',
    };
    return Scaffold(
      appBar: wide ? null : AppBar(title: Text(workspaceName)),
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
                            if (financialReports.containsKey(section))
                              OutlinedButton.icon(
                                onPressed: busy
                                    ? null
                                    : () => chooseReportDate(section!),
                                icon: const Icon(Icons.calendar_today_outlined),
                                label: Text(reportPeriod ?? 'Choose date'),
                              ),
                            if (section == 'stock-ledger')
                              OutlinedButton.icon(
                                onPressed: busy ? null : filterStockLedger,
                                icon: const Icon(Icons.filter_alt_outlined),
                                label: const Text('Filters'),
                              ),
                            if (types.containsKey(section))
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
                        if (balanceTotals != null)
                          Card(
                            child: ListTile(
                              title: const Text('Total'),
                              subtitle: Text(balanceText(balanceTotals!)),
                            ),
                          ),
                        if (reportTotals.isNotEmpty)
                          Card(
                            child: Column(
                              children: [
                                for (final total in reportTotals)
                                  ListTile(
                                    title: Text(total['label'] as String),
                                    trailing: Text(
                                      signedMoney(total['amount_cents'] as int),
                                    ),
                                  ),
                              ],
                            ),
                          ),
                        Card(
                          clipBehavior: Clip.antiAlias,
                          child: rows.isEmpty
                              ? Padding(
                                  padding: const EdgeInsets.all(28),
                                  child: Text(switch (section) {
                                    'ledger' ||
                                    'trial-balance' => 'No ledger entries yet.',
                                    'stock-balances' =>
                                      'No warehouse balances yet.',
                                    'stock-ledger' => 'No stock movements yet.',
                                    'reorder-alerts' =>
                                      'No items are at or below their reorder thresholds.',
                                    'receivables' ||
                                    'payables' => 'No outstanding invoices.',
                                    'profit-loss' ||
                                    'balance-sheet' ||
                                    'cash-activity' =>
                                      'No activity in this period.',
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
                                        'reorder-alerts' => reorderRow(
                                          rows[i] as Json,
                                        ),
                                        'stock-ledger' => stockMovementRow(
                                          rows[i] as Json,
                                        ),
                                        'receivables' ||
                                        'payables' ||
                                        'profit-loss' ||
                                        'balance-sheet' ||
                                        'cash-activity' => financialRow(
                                          rows[i] as Json,
                                        ),
                                        'trial-balance' => ListTile(
                                          title: Text(
                                            rows[i]['account'] as String,
                                          ),
                                          subtitle: Text(
                                            balanceText(rows[i] as Json),
                                          ),
                                        ),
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

  Widget reorderRow(Json item) => ListTile(
    title: Text('${item['sku']} · ${item['warehouse']}'),
    subtitle: Text(
      '${item['on_hand']} on hand · Threshold ${item['minimum']} · Target ${item['target']}',
    ),
    trailing: Text('Order ${item['suggested_quantity']}'),
  );

  Widget stockMovementRow(Json item) => ListTile(
    title: Text('${item['sku']} · ${item['warehouse']}'),
    subtitle: Text(
      '${item['number']} · ${item['created_at']}${item['reverses_id'] == null ? '' : ' · Reversal'}',
    ),
    trailing: Text('${item['quantity'] > 0 ? '+' : ''}${item['quantity']}'),
  );

  Widget financialRow(Json item) {
    if (item.containsKey('outstanding_cents')) {
      return ListTile(
        title: Text('${item['party']} · ${item['number']}'),
        subtitle: Text('Due ${item['due_on']} · ${item['bucket']}'),
        trailing: Text(signedMoney(item['outstanding_cents'] as int)),
      );
    }
    if (item.containsKey('received_cents')) {
      return ListTile(
        title: Text(item['label'] as String),
        subtitle: Text(
          'Received ${money(item['received_cents'] as int)} · Paid ${money(item['paid_cents'] as int)}',
        ),
      );
    }
    return ListTile(
      title: Text(item['label'] as String),
      subtitle: Text(item['group'] as String),
      trailing: Text(signedMoney(item['amount_cents'] as int)),
    );
  }

  String signedMoney(int cents) => '${cents < 0 ? '−' : ''}${money(cents)}';

  String money(int cents) =>
      '${cents.abs() ~/ 100}.${(cents.abs() % 100).toString().padLeft(2, '0')}';

  String balanceText(Json row) =>
      'Debit ${money(row['debit_cents'] as int)}   ·   Credit ${money(row['credit_cents'] as int)}';

  Widget ledgerRow(Json item) {
    final cents = item['amount_cents'] as int;
    final amount = money(cents);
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
                    if (item['posting_data'] case final Json posting)
                      for (final entry in posting.entries)
                        switch (entry.key) {
                          'expected_cash_cents' =>
                            'Expected cash: ${money(entry.value as int)}',
                          'counted_cash_cents' =>
                            'Counted cash: ${money(entry.value as int)}',
                          'variance_cents' =>
                            'Variance: ${entry.value < 0 ? '−' : ''}${money(entry.value as int)}',
                          'required_sheets' =>
                            'Required sheets: ${entry.value}',
                          'estimated_cost_cents' =>
                            'Estimated cost: ${money(entry.value as int)}',
                          'paper_cost_cents' =>
                            'Paper cost: ${money(entry.value as int)}',
                          'ink_cost_cents' =>
                            'Ink cost: ${money(entry.value as int)}',
                          'markup_cents' =>
                            'Markup: ${money(entry.value as int)}',
                          'quote_total_cents' =>
                            'Quoted total: ${money(entry.value as int)}',
                          _ => '${entry.key}: ${entry.value}',
                        },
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
  const DocumentEditor({
    super.key,
    required this.definition,
    required this.api,
    this.record,
  });
  final Json definition;
  final Api api;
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

  Future<void> pickDate(TextEditingController controller) async {
    final selected = await showDatePicker(
      context: context,
      initialDate: DateTime.tryParse(controller.text),
      firstDate: DateTime(1900),
      lastDate: DateTime(2200),
    );
    if (selected != null && mounted) {
      controller.text = selected.toIso8601String().substring(0, 10);
    }
  }

  Future<void> pickLink(String type, TextEditingController controller) async {
    final number = await showDialog<String>(
      context: context,
      builder: (context) => DocumentPicker(api: widget.api, type: type),
    );
    if (number != null && mounted) controller.text = number;
  }

  Widget fieldInput(String key, Json field) {
    final controller = controllers[key]!;
    final label = field['label'] as String;
    final type = field['type'];
    if (type == 'choice') {
      final options = (field['options'] as List).cast<String>();
      return DropdownButtonFormField<String>(
        initialValue: options.contains(controller.text)
            ? controller.text
            : null,
        decoration: InputDecoration(labelText: label),
        isExpanded: true,
        items: [
          for (final option in options)
            DropdownMenuItem(value: option, child: Text(option)),
        ],
        onChanged: (value) => controller.text = value ?? '',
        validator: (value) => value == null ? 'Choose an option.' : null,
      );
    }

    final target = field['target'] as String?;
    return TextFormField(
      controller: controller,
      maxLength: switch (type) {
        'integer' => 12,
        'code' => 64,
        'date' => 10,
        _ => 160,
      },
      decoration: InputDecoration(
        labelText: label,
        hintText: type == 'date' ? 'YYYY-MM-DD' : null,
        suffixIcon: type == 'date'
            ? IconButton(
                tooltip: 'Choose a date',
                onPressed: () => pickDate(controller),
                icon: const Icon(Icons.calendar_today_outlined),
              )
            : target == null
            ? null
            : IconButton(
                tooltip: 'Find a submitted document',
                onPressed: () => pickLink(target, controller),
                icon: const Icon(Icons.search),
              ),
      ),
      keyboardType: type == 'integer'
          ? TextInputType.number
          : TextInputType.text,
      validator: (value) {
        final input = value!.trim();
        if (input.isEmpty) {
          return field['required'] == true ? 'This field is required.' : null;
        }
        if (type == 'date') {
          final date = DateTime.tryParse(input);
          if (date == null ||
              date.toIso8601String().split('T').first != input) {
            return 'Enter a valid date as YYYY-MM-DD.';
          }
        }
        if (type == 'code' &&
            !RegExp(r'^[A-Za-z0-9][A-Za-z0-9._-]*$').hasMatch(input)) {
          return 'Use letters, numbers, periods, underscores, or hyphens.';
        }
        if (type == 'integer') {
          final number = int.tryParse(input);
          final minimum = field['min'] as int? ?? 1;
          final maximum = field['max'] as int? ?? 100000000000;
          if (number == null || number < minimum || number > maximum) {
            return 'Enter a whole number from $minimum to $maximum.';
          }
        }
        return null;
      },
    );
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
                  child: fieldInput(entry.key, entry.value as Json),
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
                if (field.value.text.trim().isNotEmpty)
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

class DocumentPicker extends StatefulWidget {
  const DocumentPicker({super.key, required this.api, required this.type});
  final Api api;
  final String type;

  @override
  State<DocumentPicker> createState() => _DocumentPickerState();
}

class _DocumentPickerState extends State<DocumentPicker> {
  final search = TextEditingController();
  late Future<Json> results;
  int page = 1;

  @override
  void initState() {
    super.initState();
    results = fetch();
  }

  @override
  void dispose() {
    search.dispose();
    super.dispose();
  }

  Future<Json> fetch() {
    final term = Uri.encodeQueryComponent(search.text.trim());
    return widget.api.request(
      'GET',
      'documents?type=${widget.type}&status=1&page=$page&q=$term',
    );
  }

  void load(int nextPage) {
    setState(() {
      page = nextPage;
      results = fetch();
    });
  }

  @override
  Widget build(BuildContext context) => AlertDialog(
    title: const Text('Choose a submitted document'),
    content: SizedBox(
      width: 440,
      height: 390,
      child: Column(
        children: [
          TextField(
            controller: search,
            onSubmitted: (_) => load(1),
            decoration: InputDecoration(
              labelText: 'Title or document number',
              suffixIcon: IconButton(
                tooltip: 'Search',
                onPressed: () => load(1),
                icon: const Icon(Icons.search),
              ),
            ),
          ),
          Expanded(
            child: FutureBuilder<Json>(
              future: results,
              builder: (context, snapshot) {
                if (snapshot.connectionState != ConnectionState.done) {
                  return const Center(child: CircularProgressIndicator());
                }
                if (snapshot.hasError) {
                  return Center(child: Text(snapshot.error.toString()));
                }
                final items = snapshot.data!['data'] as List;
                if (items.isEmpty) {
                  return const Center(
                    child: Text('No submitted documents found.'),
                  );
                }
                return Column(
                  children: [
                    Expanded(
                      child: ListView(
                        children: [
                          for (final item in items)
                            ListTile(
                              title: Text(item['title'] as String),
                              subtitle: Text(item['number'] as String),
                              onTap: () => Navigator.pop(
                                context,
                                item['number'] as String,
                              ),
                            ),
                        ],
                      ),
                    ),
                    Row(
                      mainAxisAlignment: MainAxisAlignment.end,
                      children: [
                        IconButton(
                          tooltip: 'Previous page',
                          onPressed: page > 1 ? () => load(page - 1) : null,
                          icon: const Icon(Icons.chevron_left),
                        ),
                        Text('$page / ${snapshot.data!['last_page']}'),
                        IconButton(
                          tooltip: 'Next page',
                          onPressed: page < (snapshot.data!['last_page'] as int)
                              ? () => load(page + 1)
                              : null,
                          icon: const Icon(Icons.chevron_right),
                        ),
                      ],
                    ),
                  ],
                );
              },
            ),
          ),
        ],
      ),
    ),
    actions: [
      TextButton(
        onPressed: () => Navigator.pop(context),
        child: const Text('Back'),
      ),
    ],
  );
}
