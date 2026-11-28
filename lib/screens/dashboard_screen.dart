import 'dart:async';

import 'package:flutter/material.dart';
import '../models/department.dart';
import '../models/plan_item.dart';
import '../models/unplanned_activity.dart';
import '../services/api_service.dart';
import '../services/auth_service.dart';
import '../services/notification_service.dart';
import '../widgets/telegram_connect_dialog.dart';
import '../theme/app_theme.dart';
import 'document_editor_screen.dart';
import 'change_password_screen.dart';
import 'office_reports_screen.dart';
import 'user_management_screen.dart';

class DashboardScreen extends StatelessWidget {
  final List<PlanItem> plans;
  final List<UnplannedActivity> unplannedActivities;
  final VoidCallback onRefresh;
  final VoidCallback onLogout;
  final Function(String departmentId) onSelectDepartment;
  final VoidCallback onOpenUnplanned;

  const DashboardScreen({
    super.key,
    required this.plans,
    required this.unplannedActivities,
    required this.onRefresh,
    required this.onLogout,
    required this.onSelectDepartment,
    required this.onOpenUnplanned,
  });

  void _showNotificationsSheet(
    BuildContext context,
    List<PlanItem> overduePlans,
    List<PlanItem> postponedPlans,
    List<PlanItem> reportedPlans,
  ) {
    // PR #49: refresh the server notifications when the sheet opens,
    // so the list is never stale.
    NotificationService().fetchNotifications();
    showModalBottomSheet(
      context: context,
      isScrollControlled: true,
      backgroundColor: Colors.transparent,
      builder: (ctx) {
        return Container(
          height: MediaQuery.of(context).size.height * 0.78,
          decoration: const BoxDecoration(
            color: Colors.white,
            borderRadius: BorderRadius.vertical(top: Radius.circular(24)),
          ),
          child: DefaultTabController(
            length: 4,
            // PR #49: the sheet listens to the notification service, so
            // the server tab and its unread count refresh when the 60 s
            // poll brings new items.
            child: ListenableBuilder(
              listenable: NotificationService(),
              builder: (_, _) => Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Center(
                  child: Container(
                    margin: const EdgeInsets.only(top: 12, bottom: 8),
                    width: 44,
                    height: 5,
                    decoration: BoxDecoration(
                      color: Colors.grey.shade300,
                      borderRadius: BorderRadius.circular(10),
                    ),
                  ),
                ),
                Padding(
                  padding: const EdgeInsets.symmetric(horizontal: 20, vertical: 10),
                  child: Row(
                    mainAxisAlignment: MainAxisAlignment.spaceBetween,
                    children: [
                      Row(
                        children: [
                          Container(
                            padding: const EdgeInsets.all(8),
                            decoration: BoxDecoration(
                              color: AppTheme.primaryMaroon.withAlpha(25),
                              shape: BoxShape.circle,
                            ),
                            child: const Icon(Icons.notifications_active, color: AppTheme.primaryMaroon, size: 22),
                          ),
                          const SizedBox(width: 12),
                          const Text(
                            'የማሳወቂያ ማዕከል',
                            style: TextStyle(fontWeight: FontWeight.bold, fontSize: 17, color: AppTheme.primaryMaroon),
                          ),
                        ],
                      ),
                      IconButton(
                        icon: const Icon(Icons.close, color: AppTheme.textMuted),
                        onPressed: () => Navigator.pop(ctx),
                      ),
                    ],
                  ),
                ),
                TabBar(
                  labelColor: AppTheme.primaryMaroon,
                  indicatorColor: AppTheme.primaryMaroon,
                  indicatorWeight: 3,
                  labelStyle: const TextStyle(fontWeight: FontWeight.bold, fontSize: 13),
                  unselectedLabelColor: AppTheme.textMuted,
                  tabs: [
                    Tab(text: '🚨 ያዘገዩ (${overduePlans.length})'),
                    Tab(text: '📅 የተላለፉ (${postponedPlans.length})'),
                    Tab(text: '📋 ሪፖርቶች (${reportedPlans.length})'),
                    // PR #49: server notifications — the same events the
                    // bot sends to Telegram (report arrived / approved /
                    // revision requested). Count = unread, live.
                    Tab(
                      text: NotificationService().unreadCount > 0
                          ? '💬 ማሳወቂያዎች (${NotificationService().unreadCount})'
                          : '💬 ማሳወቂያዎች',
                    ),
                  ],
                ),
                const Divider(height: 1),
                Expanded(
                  child: TabBarView(
                    children: [
                      // 1. ያዘገዩ
                      overduePlans.isEmpty
                          ? _buildEmptyState('ምንም ያዘገየ እቅድ የለም! ሁሉም በሰዓቱ እየተከናወነ ነው።', Icons.check_circle_outline)
                          : ListView.builder(
                              padding: const EdgeInsets.all(16),
                              itemCount: overduePlans.length,
                              itemBuilder: (c, i) {
                                final p = overduePlans[i];
                                return Container(
                                  margin: const EdgeInsets.only(bottom: 10),
                                  decoration: BoxDecoration(
                                    color: AppTheme.redBg,
                                    borderRadius: BorderRadius.circular(14),
                                    border: Border.all(color: AppTheme.redDanger.withAlpha(50)),
                                  ),
                                  child: ListTile(
                                    contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 6),
                                    leading: const CircleAvatar(
                                      backgroundColor: AppTheme.redDanger,
                                      child: Icon(Icons.alarm, color: Colors.white, size: 20),
                                    ),
                                    title: Text(p.title, style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 13)),
                                    subtitle: Text(
                                      'ክፍል፦ ${p.departmentName}\nየማስፈጸሚያ ወር፦ መስከረም / ጥቅምት',
                                      style: const TextStyle(fontSize: 11, color: AppTheme.textSecondary),
                                    ),
                                    trailing: const Icon(Icons.arrow_forward_ios, size: 14, color: AppTheme.redDanger),
                                    onTap: () {
                                      Navigator.pop(ctx);
                                      onSelectDepartment(p.departmentId);
                                    },
                                  ),
                                );
                              },
                            ),

                      // 2. የተላለፉ
                      postponedPlans.isEmpty
                          ? _buildEmptyState('የተላለፈ እቅድ አልተገኘም።', Icons.calendar_today_outlined)
                          : ListView.builder(
                              padding: const EdgeInsets.all(16),
                              itemCount: postponedPlans.length,
                              itemBuilder: (c, i) {
                                final p = postponedPlans[i];
                                return Container(
                                  margin: const EdgeInsets.only(bottom: 10),
                                  decoration: BoxDecoration(
                                    color: AppTheme.amberBg,
                                    borderRadius: BorderRadius.circular(14),
                                    border: Border.all(color: AppTheme.amberWarning.withAlpha(50)),
                                  ),
                                  child: ListTile(
                                    contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 6),
                                    leading: const CircleAvatar(
                                      backgroundColor: AppTheme.amberWarning,
                                      child: Icon(Icons.update, color: Colors.white, size: 20),
                                    ),
                                    title: Text(p.title, style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 13)),
                                    subtitle: Text(
                                      'ክፍል፦ ${p.departmentName}\nአዲስ ቀን፦ ${p.postponedDate ?? "ያልተጠቀሰ"}\nምክንያት፦ ${p.postponeReason ?? "ያልተገለጸ"}',
                                      style: const TextStyle(fontSize: 11, color: AppTheme.textSecondary),
                                    ),
                                    // PR #46: postponed items had NO onTap —
                                    // tapping them did nothing. They now
                                    // navigate to Plans like overdue items.
                                    trailing: const Icon(Icons.arrow_forward_ios, size: 14, color: AppTheme.amberWarning),
                                    onTap: () {
                                      Navigator.pop(ctx);
                                      onSelectDepartment(p.departmentId);
                                    },
                                  ),
                                );
                              },
                            ),

                      // 3. የቀረቡ ሪፖርቶች
                      reportedPlans.isEmpty
                          ? _buildEmptyState('እስካሁን የቀረበ ሪፖርት የለም።', Icons.description_outlined)
                          : ListView.builder(
                              padding: const EdgeInsets.all(16),
                              itemCount: reportedPlans.length,
                              itemBuilder: (c, i) {
                                final p = reportedPlans[i];
                                return Container(
                                  margin: const EdgeInsets.only(bottom: 10),
                                  decoration: BoxDecoration(
                                    color: AppTheme.greenBg,
                                    borderRadius: BorderRadius.circular(14),
                                    border: Border.all(color: AppTheme.greenSuccess.withAlpha(50)),
                                  ),
                                  child: ListTile(
                                    contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 6),
                                    leading: const CircleAvatar(
                                      backgroundColor: AppTheme.greenSuccess,
                                      child: Icon(Icons.done_all, color: Colors.white, size: 20),
                                    ),
                                    title: Text(p.title, style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 13)),
                                    subtitle: Text(
                                      'ክፍል፦ ${p.departmentName}\nየተከናወነ፦ ${p.doneDetails ?? "ዝርዝር አለ"}\nደረጃ፦ ${p.progressPercent}% ተጠናቋል',
                                      style: const TextStyle(fontSize: 11, color: AppTheme.textSecondary),
                                    ),
                                    // PR #46: report items had NO onTap —
                                    // tapping them did nothing. They now
                                    // navigate to Plans like overdue items.
                                    trailing: const Icon(Icons.arrow_forward_ios, size: 14, color: AppTheme.greenSuccess),
                                    onTap: () {
                                      Navigator.pop(ctx);
                                      onSelectDepartment(p.departmentId);
                                    },
                                  ),
                                );
                              },
                            ),

                      // 4. የሰርቨር ማሳወቂያዎች (PR #49) — report arrived /
                      // approved / revision requested, and announcements.
                      // The bot sends the same events to Telegram; the
                      // app now shows them too, with a pop-up on arrival.
                      _buildServerNotificationsTab(context, ctx),
                    ],
                  ),
                ),
              ],
              ),
            ),
          ),
        );
      },
    );
  }

  // ------------------------------------------------------------------
  // PR #49 — server notifications tab (4th tab of the bell sheet).
  // ------------------------------------------------------------------

  /// Icon + colour for a server notification by type.
  (IconData, Color) _notificationIcon(AppNotification n) {
    switch (n.type) {
      case 'report_submitted':
        return (Icons.description_rounded, AppTheme.blueInfo);
      case 'report_approved':
        return (Icons.check_circle_rounded, AppTheme.greenSuccess);
      case 'revision_requested':
        return (Icons.warning_amber_rounded, AppTheme.amberWarning);
      case 'announcement':
        return (Icons.campaign_rounded, AppTheme.purpleAccent);
      default:
        return (Icons.notifications_rounded, AppTheme.primaryMaroon);
    }
  }

  /// Relative time for a server `created_at` stamp ("2026-11-28
  /// 21:30:00"). The server runs on Africa/Addis_Ababa, same as the
  /// device, so the stamp is parsed as local time. Unparseable
  /// stamps are shown as-is.
  String _relativeTime(String createdAt) {
    final parsed = DateTime.tryParse(createdAt);
    if (parsed == null) return createdAt;
    final diff = DateTime.now().difference(parsed);
    if (diff.isNegative || diff.inMinutes < 1) return 'አሁን';
    if (diff.inMinutes < 60) return '${diff.inMinutes} ደቂቃ በፊት';
    if (diff.inHours < 24) return '${diff.inHours} ሰዓት በፊት';
    if (diff.inDays == 1) return 'ትናንት';
    if (diff.inDays < 7) return '${diff.inDays} ቀን በፊት';
    return createdAt;
  }

  /// The 4th tab: the server notifications list. Unread rows are
  /// highlighted; tapping one marks it read and opens its report or
  /// plan when one can be opened safely.
  Widget _buildServerNotificationsTab(
    BuildContext dashboardCtx,
    BuildContext sheetCtx,
  ) {
    final service = NotificationService();
    final items = service.notifications;
    final unread = service.unreadCount;
    if (!service.hasLoaded && items.isEmpty) {
      return const Center(child: CircularProgressIndicator());
    }
    if (items.isEmpty) {
      return _buildEmptyState(
          'እስካሁን ምንም ማሳወቂያ የለም።', Icons.notifications_off_outlined);
    }
    return Column(
      children: [
        if (unread > 0)
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 12, 16, 0),
            child: Row(
              mainAxisAlignment: MainAxisAlignment.end,
              children: [
                TextButton.icon(
                  onPressed: () => service.markAllAsRead(),
                  icon: const Icon(Icons.done_all, size: 16),
                  label: const Text('ሁሉንም አንብቤአለሁ'),
                  style: TextButton.styleFrom(
                    foregroundColor: AppTheme.primaryMaroon,
                  ),
                ),
              ],
            ),
          ),
        Expanded(
          child: ListView.builder(
            padding: const EdgeInsets.fromLTRB(16, 4, 16, 16),
            itemCount: items.length,
            itemBuilder: (c, i) {
              final n = items[i];
              final (icon, color) = _notificationIcon(n);
              final canOpen = n.targetId != null &&
                  n.targetId!.isNotEmpty &&
                  const {
                    'report_submitted',
                    'report_approved',
                    'revision_requested',
                  }.contains(n.type);
              return Container(
                margin: const EdgeInsets.only(bottom: 10),
                decoration: BoxDecoration(
                  color: n.isRead
                      ? Colors.white
                      : AppTheme.primaryMaroon.withAlpha(12),
                  borderRadius: BorderRadius.circular(14),
                  border: Border.all(
                    color: n.isRead
                        ? AppTheme.borderLight
                        : AppTheme.primaryMaroon.withAlpha(60),
                  ),
                ),
                child: ListTile(
                  contentPadding:
                      const EdgeInsets.symmetric(horizontal: 14, vertical: 6),
                  leading: CircleAvatar(
                    backgroundColor: color,
                    child: Icon(icon, color: Colors.white, size: 20),
                  ),
                  title: Text(
                    n.title,
                    style: TextStyle(
                      fontWeight:
                          n.isRead ? FontWeight.normal : FontWeight.bold,
                      fontSize: 13,
                    ),
                  ),
                  subtitle: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      const SizedBox(height: 2),
                      Text(
                        n.message,
                        style: const TextStyle(
                            fontSize: 11, color: AppTheme.textSecondary),
                        maxLines: 2,
                        overflow: TextOverflow.ellipsis,
                      ),
                      const SizedBox(height: 4),
                      Text(
                        _relativeTime(n.createdAt),
                        style: const TextStyle(
                            fontSize: 10, color: AppTheme.textMuted),
                      ),
                    ],
                  ),
                  trailing: n.isRead
                      ? (canOpen
                          ? const Icon(Icons.arrow_forward_ios,
                              size: 14, color: AppTheme.textMuted)
                          : null)
                      : Container(
                          width: 10,
                          height: 10,
                          decoration: const BoxDecoration(
                            color: AppTheme.primaryMaroon,
                            shape: BoxShape.circle,
                          ),
                        ),
                  onTap: () =>
                      _onServerNotificationTap(dashboardCtx, sheetCtx, n),
                ),
              );
            },
          ),
        ),
      ],
    );
  }

  /// Tapping a server notification marks it read, then — when its
  /// target_id is a report the user can open — navigates to it: a new
  /// report awaiting review opens Office Review (office only); a
  /// decision on my own report opens my department's Plans page,
  /// where the office decision shows on the plan card (PR #44).
  /// Anything else (announcement, no target, report deleted meanwhile)
  /// only marks it read. The read is fire-and-forget — the row and
  /// the badge update at once from the local state, and a slow
  /// network must never hold up the navigation.
  Future<void> _onServerNotificationTap(
    BuildContext dashboardCtx,
    BuildContext sheetCtx,
    AppNotification n,
  ) async {
    unawaited(NotificationService().markAsRead(n.id));
    final targetId = n.targetId;
    const reportTypes = {
      'report_submitted',
      'report_approved',
      'revision_requested',
    };
    if (targetId == null ||
        targetId.isEmpty ||
        !reportTypes.contains(n.type)) {
      return;
    }
    // target_id is a report id — resolve it to its plan's department.
    String? reportDeptId;
    try {
      final reports = await ApiService().getReports();
      for (final r in reports) {
        if (r['id'] == targetId) {
          reportDeptId = r['department_id']?.toString();
          break;
        }
      }
    } catch (_) {}
    if (!sheetCtx.mounted) return; // user closed the sheet meanwhile
    Navigator.pop(sheetCtx);
    if (n.type == 'report_submitted' && AuthService.isSuperAdmin) {
      if (dashboardCtx.mounted) {
        Navigator.of(dashboardCtx).push(
          MaterialPageRoute(builder: (_) => const OfficeReportsScreen()),
        );
      }
      return;
    }
    final deptId = reportDeptId ?? AuthService.currentDepartment?.id;
    if (deptId == null || deptId.isEmpty) return;
    onSelectDepartment(deptId);
  }

  Widget _buildEmptyState(String text, IconData icon) {
    return Center(
      child: Padding(
        padding: const EdgeInsets.all(24),
        child: Column(
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            Icon(icon, size: 48, color: AppTheme.textMuted.withAlpha(120)),
            const SizedBox(height: 12),
            Text(
              text,
              textAlign: TextAlign.center,
              style: const TextStyle(color: AppTheme.textMuted, fontSize: 13),
            ),
          ],
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final currentDept = AuthService.currentDepartment;
    final isSuper = AuthService.isSuperAdmin;
    // 2026-11-26: the control department (can_view_all) sees all
    // departments' plans here too — view-only, like the office.
    final canViewAll = isSuper || AuthService.canViewAll;

    final visiblePlans = canViewAll
        ? plans
        : plans
            .where((p) =>
                p.departmentName.contains(currentDept?.shortName ?? '') ||
                p.departmentId == currentDept?.id)
            .toList();

    final totalPlans = visiblePlans.length;
    final completedPlans = visiblePlans.where((p) => p.isCompleted).length;
    final inProgressPlans = visiblePlans.where((p) => p.isInProgress).length;
    final overallPercent = totalPlans > 0 ? ((completedPlans / totalPlans) * 100).toInt() : 0;

    final postponedPlans = visiblePlans.where((p) => p.isPostponed).toList();
    final reportedPlans = visiblePlans.where((p) => p.hasReport || p.progressPercent > 0).toList();
    // Audit fix 2026-11-25: overdue now means the plan's real due date
    // has passed with no report (PlanItem.isOverdue, server due_date).
    // Before, this counted every plan scheduled in መስከረም/ጥቅምት.
    final overduePlans = visiblePlans.where((p) => p.isOverdue).toList();

    final totalNotifications = overduePlans.length + postponedPlans.length;
    final totalUnplanned = unplannedActivities.length;

    return Scaffold(
      backgroundColor: AppTheme.surfaceBg,
      appBar: AppBar(
        title: Text(isSuper ? 'የፅ/ቤት ማዕከላዊ መቆጣጠሪያ' : '${currentDept?.name}'),
        actions: [
          // የማሳወቂያ ደወል (PR #49: the badge shows the server unread
          // count once the service has loaded; before that it falls
          // back to the overdue + postponed plan count, as before).
          ListenableBuilder(
            listenable: NotificationService(),
            builder: (_, _) {
              final service = NotificationService();
              final badgeCount =
                  service.hasLoaded ? service.unreadCount : totalNotifications;
              return Stack(
                alignment: Alignment.center,
                children: [
                  IconButton(
                    icon: const Icon(Icons.notifications_outlined, color: Colors.white),
                    tooltip: 'ማሳወቂያዎች',
                    onPressed: () => _showNotificationsSheet(context, overduePlans, postponedPlans, reportedPlans),
                  ),
                  if (badgeCount > 0)
                    Positioned(
                      right: 8,
                      top: 8,
                      child: Container(
                        padding: const EdgeInsets.all(4),
                        decoration: const BoxDecoration(
                          color: AppTheme.brightGold,
                          shape: BoxShape.circle,
                        ),
                        constraints: const BoxConstraints(minWidth: 16, minHeight: 16),
                        child: Text(
                          '$badgeCount',
                          style: const TextStyle(color: AppTheme.darkMaroon, fontSize: 10, fontWeight: FontWeight.bold),
                          textAlign: TextAlign.center,
                        ),
                      ),
                    ),
                ],
              );
            },
          ),
          // 2026-11-26 (M3): the bot token may only be changed by the
          // office (super admin) and the education department — other
          // users do not even see the Telegram settings button.
          if (AuthService.isSuperAdmin ||
              AuthService.currentDepartment?.id == 'education')
            IconButton(
              icon: const Icon(Icons.telegram, color: Colors.white),
              tooltip: 'የቴሌግራም ቦት ቅንብር',
              onPressed: () => TelegramConnectDialog.show(context),
            ),
          IconButton(
            icon: const Icon(Icons.refresh),
            onPressed: onRefresh,
            tooltip: 'አድስ',
          ),
          // Audit fix 2026-11-25: የይለፍ ቃል መቀየሪያ (ከዚህ በፊት በአፕ ውስጥ አልነበረም)።
          IconButton(
            icon: const Icon(Icons.lock_reset, color: Colors.white),
            tooltip: 'የይለፍ ቃል ቀይር',
            onPressed: () {
              Navigator.of(context).push(
                MaterialPageRoute(builder: (_) => const ChangePasswordScreen()),
              );
            },
          ),
          IconButton(
            icon: const Icon(Icons.logout),
            onPressed: onLogout,
            tooltip: 'ውጣ',
          ),
        ],
      ),
      body: SingleChildScrollView(
        padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            // 🌟 1. ፕሪሚየም የራስጌ ባነር (Hero Executive Banner)
            Container(
              padding: const EdgeInsets.all(20),
              decoration: BoxDecoration(
                gradient: AppTheme.primaryGradient,
                borderRadius: BorderRadius.circular(22),
                boxShadow: AppTheme.primaryGlow,
              ),
              child: Row(
                children: [
                  Container(
                    width: 68,
                    height: 68,
                    decoration: BoxDecoration(
                      color: Colors.white,
                      shape: BoxShape.circle,
                      border: Border.all(color: AppTheme.secondaryGold, width: 2.5),
                      boxShadow: [
                        BoxShadow(
                          color: Colors.black.withAlpha(40),
                          blurRadius: 10,
                          offset: const Offset(0, 4),
                        ),
                      ],
                    ),
                    padding: const EdgeInsets.all(4),
                    child: ClipOval(
                      child: Image.asset('assets/icon.png', fit: BoxFit.contain),
                    ),
                  ),
                  const SizedBox(width: 16),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          currentDept?.name ?? 'ዐጸደ ትጉሃን ሰንበት ት/ቤት',
                          style: const TextStyle(
                            color: Colors.white,
                            fontSize: 16,
                            fontWeight: FontWeight.bold,
                            letterSpacing: 0.2,
                          ),
                        ),
                        const SizedBox(height: 4),
                        Text(
                          isSuper ? 'የ10ሩ ክፍላት የ2019 ዓ.ም ማዕከላዊ ቁጥጥር' : 'የክፍሉ የ2019 ዓ.ም የስራ አፈፃፀም',
                          style: const TextStyle(color: AppTheme.lightGold, fontSize: 12),
                        ),
                        const SizedBox(height: 10),
                        // የአፈፃፀም ባር
                        Row(
                          children: [
                            Expanded(
                              child: ClipRRect(
                                borderRadius: BorderRadius.circular(8),
                                child: LinearProgressIndicator(
                                  value: totalPlans > 0 ? (completedPlans / totalPlans) : 0,
                                  backgroundColor: Colors.white24,
                                  valueColor: const AlwaysStoppedAnimation<Color>(AppTheme.brightGold),
                                  minHeight: 8,
                                ),
                              ),
                            ),
                            const SizedBox(width: 10),
                            Container(
                              padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
                              decoration: BoxDecoration(
                                color: AppTheme.secondaryGold,
                                borderRadius: BorderRadius.circular(8),
                              ),
                              child: Text(
                                '$overallPercent%',
                                style: const TextStyle(
                                  color: Colors.white,
                                  fontWeight: FontWeight.bold,
                                  fontSize: 12,
                                ),
                              ),
                            ),
                          ],
                        ),
                      ],
                    ),
                  ),
                ],
              ),
            ),
            const SizedBox(height: 18),

            // ⚡ 2. ፈጣን ተግባራት (Quick Actions Grid)
            Row(
              children: [
                _buildQuickAction(
                  context,
                  title: 'Word ጽሑፍ',
                  subtitle: 'ሪፖርት/ደብዳቤ',
                  icon: Icons.article_rounded,
                  color: const Color(0xFF2B579A),
                  onTap: () {
                    Navigator.push(
                      context,
                      MaterialPageRoute(builder: (ctx) => const DocumentEditorScreen()),
                    );
                  },
                ),
                const SizedBox(width: 10),
                _buildQuickAction(
                  context,
                  title: 'ያልታቀዱ',
                  subtitle: '$totalUnplanned ስራዎች',
                  icon: Icons.add_task_rounded,
                  color: AppTheme.primaryMaroon,
                  onTap: onOpenUnplanned,
                ),
              ],
            ),
            const SizedBox(height: 18),

            // 👥 ተጠቃሚዎች አስተዳደር — ለጽ/ቤት (Super Admin) ብቻ (2026-11-26)
            if (isSuper) ...[
              InkWell(
                onTap: () {
                  Navigator.push(
                    context,
                    MaterialPageRoute(
                      builder: (ctx) => const UserManagementScreen(),
                    ),
                  );
                },
                borderRadius: BorderRadius.circular(16),
                child: Container(
                  padding: const EdgeInsets.all(14),
                  decoration: BoxDecoration(
                    color: Colors.white,
                    borderRadius: BorderRadius.circular(16),
                    border: Border.all(color: AppTheme.borderLight),
                    boxShadow: AppTheme.cardShadow,
                  ),
                  child: Row(
                    children: [
                      Container(
                        width: 44,
                        height: 44,
                        decoration: BoxDecoration(
                          color: AppTheme.primaryMaroon.withOpacity(0.1),
                          shape: BoxShape.circle,
                        ),
                        child: const Icon(
                          Icons.people_rounded,
                          color: AppTheme.primaryMaroon,
                        ),
                      ),
                      const SizedBox(width: 12),
                      const Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              'ተጠቃሚዎች አስተዳደር',
                              style: TextStyle(
                                fontWeight: FontWeight.bold,
                                fontSize: 15,
                              ),
                            ),
                            SizedBox(height: 2),
                            Text(
                              'አዲስ user ጨምር • password reset • user ማሰናከል',
                              style: TextStyle(
                                fontSize: 12,
                                color: AppTheme.textSecondary,
                              ),
                            ),
                          ],
                        ),
                      ),
                      const Icon(
                        Icons.chevron_right_rounded,
                        color: AppTheme.textMuted,
                      ),
                    ],
                  ),
                ),
              ),
              const SizedBox(height: 18),
            ],

            // 🚨 3. የማሳወቂያ ማጠቃለያ ባነር
            InkWell(
              onTap: () => _showNotificationsSheet(context, overduePlans, postponedPlans, reportedPlans),
              borderRadius: BorderRadius.circular(16),
              child: Container(
                padding: const EdgeInsets.all(14),
                decoration: BoxDecoration(
                  color: Colors.white,
                  borderRadius: BorderRadius.circular(16),
                  border: Border.all(color: AppTheme.secondaryGold.withAlpha(90)),
                  boxShadow: AppTheme.cardShadow,
                ),
                child: Row(
                  children: [
                    Container(
                      padding: const EdgeInsets.all(10),
                      decoration: BoxDecoration(
                        color: AppTheme.lightGold,
                        borderRadius: BorderRadius.circular(12),
                      ),
                      child: const Icon(Icons.flash_on_rounded, color: AppTheme.secondaryGold, size: 22),
                    ),
                    const SizedBox(width: 12),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          const Text(
                            'የእቅድ ክትትል እና የማሳወቂያ ማዕከል',
                            style: TextStyle(fontWeight: FontWeight.bold, fontSize: 13, color: AppTheme.primaryMaroon),
                          ),
                          const SizedBox(height: 2),
                          Text(
                            '${reportedPlans.length} ሪፖርቶች ቀርበዋል | ${postponedPlans.length} ተላልፈዋል | ${overduePlans.length} ያዘገዩ አሉ',
                            style: const TextStyle(fontSize: 11, color: AppTheme.textSecondary),
                          ),
                        ],
                      ),
                    ),
                    const Icon(Icons.arrow_forward_ios, size: 14, color: AppTheme.primaryMaroon),
                  ],
                ),
              ),
            ),
            const SizedBox(height: 18),

            // 📊 4. ዘመናዊ KPI ስታቲስቲክስ ካርዶች
            const Text(
              'የአፈፃፀም ማጠቃለያ ቁጥሮች',
              style: TextStyle(fontSize: 15, fontWeight: FontWeight.bold, color: AppTheme.primaryMaroon),
            ),
            const SizedBox(height: 10),
            Row(
              children: [
                _buildModernStatCard('ጠቅላላ እቅዶች', '$totalPlans', Icons.list_alt_rounded, AppTheme.primaryMaroon, AppTheme.surfaceBg),
                const SizedBox(width: 10),
                _buildModernStatCard('የተጠናቀቁ', '$completedPlans', Icons.check_circle_rounded, AppTheme.greenSuccess, AppTheme.greenBg),
                const SizedBox(width: 10),
                _buildModernStatCard('በሂደት ላይ', '$inProgressPlans', Icons.timelapse_rounded, AppTheme.amberWarning, AppTheme.amberBg),
              ],
            ),
            const SizedBox(height: 10),
            Row(
              children: [
                _buildModernStatCard('የተላለፉ', '${postponedPlans.length}', Icons.update_rounded, AppTheme.purpleAccent, AppTheme.purpleBg),
                const SizedBox(width: 10),
                _buildModernStatCard('ሪፖርቶች', '${reportedPlans.length}', Icons.assignment_turned_in_rounded, AppTheme.blueInfo, AppTheme.blueBg),
                const SizedBox(width: 10),
                _buildModernStatCard('ያዘገዩ', '${overduePlans.length}', Icons.alarm_rounded, overduePlans.isNotEmpty ? AppTheme.redDanger : AppTheme.textMuted, overduePlans.isNotEmpty ? AppTheme.redBg : AppTheme.surfaceBg),
              ],
            ),
            const SizedBox(height: 24),

            // 🏛 5. የ 10ሩ ክፍላት የደረጃ ሰንጠረዥ (ለፅ/ቤት)
            if (isSuper) ...[
              Row(
                mainAxisAlignment: MainAxisAlignment.spaceBetween,
                children: [
                  const Text(
                    'የ 10ሩ ክፍላት የአፈፃፀም ደረጃ',
                    style: TextStyle(fontSize: 15, fontWeight: FontWeight.bold, color: AppTheme.primaryMaroon),
                  ),
                  Container(
                    padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                    decoration: BoxDecoration(
                      color: AppTheme.primaryMaroon.withAlpha(15),
                      borderRadius: BorderRadius.circular(10),
                    ),
                    child: const Text('2019 ዓ.ም', style: TextStyle(color: AppTheme.primaryMaroon, fontSize: 11, fontWeight: FontWeight.bold)),
                  ),
                ],
              ),
              const SizedBox(height: 12),
              ListView.builder(
                shrinkWrap: true,
                physics: const NeverScrollableScrollPhysics(),
                itemCount: Department.allDepartments.length,
                itemBuilder: (ctx, index) {
                  final dept = Department.allDepartments[index];
                  final deptPlans = plans.where((p) => p.departmentName.contains(dept.shortName) || p.departmentId == dept.id).toList();
                  final deptCompleted = deptPlans.where((p) => p.isCompleted).length;
                  final deptPostponed = deptPlans.where((p) => p.isPostponed).length;
                  final deptPercent = deptPlans.isNotEmpty ? ((deptCompleted / deptPlans.length) * 100).toInt() : 0;

                  // የሜዳሊያ ወይም የደረጃ ምልክት
                  String badge = '${index + 1}';
                  Color badgeBg = AppTheme.primaryMaroon.withAlpha(20);
                  Color badgeColor = AppTheme.primaryMaroon;
                  if (index == 0) {
                    badge = '🥇';
                    badgeBg = const Color(0xFFFFD700).withAlpha(50);
                  } else if (index == 1) {
                    badge = '🥈';
                    badgeBg = const Color(0xFFC0C0C0).withAlpha(50);
                  } else if (index == 2) {
                    badge = '🥉';
                    badgeBg = const Color(0xFFCD7F32).withAlpha(50);
                  }

                  return Container(
                    margin: const EdgeInsets.only(bottom: 10),
                    decoration: BoxDecoration(
                      color: Colors.white,
                      borderRadius: BorderRadius.circular(16),
                      border: Border.all(color: AppTheme.borderLight),
                      boxShadow: AppTheme.cardShadow,
                    ),
                    child: ListTile(
                      contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 8),
                      leading: Container(
                        width: 38,
                        height: 38,
                        decoration: BoxDecoration(
                          color: badgeBg,
                          shape: BoxShape.circle,
                        ),
                        alignment: Alignment.center,
                        child: Text(
                          badge,
                          style: TextStyle(fontWeight: FontWeight.bold, fontSize: index < 3 ? 16 : 13, color: badgeColor),
                        ),
                      ),
                      title: Text(dept.name, style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 13)),
                      subtitle: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          const SizedBox(height: 4),
                          Text(
                            'ጠቅላላ እቅድ፡ ${deptPlans.length} | የተጠናቀቁ፡ $deptCompleted${deptPostponed > 0 ? " | የተላለፉ: $deptPostponed" : ""}',
                            style: const TextStyle(fontSize: 11, color: AppTheme.textSecondary),
                          ),
                          const SizedBox(height: 6),
                          ClipRRect(
                            borderRadius: BorderRadius.circular(4),
                            child: LinearProgressIndicator(
                              value: deptPlans.isNotEmpty ? (deptCompleted / deptPlans.length) : 0,
                              backgroundColor: Colors.grey.shade100,
                              color: deptPercent == 100 ? AppTheme.greenSuccess : AppTheme.secondaryGold,
                              minHeight: 6,
                            ),
                          ),
                        ],
                      ),
                      trailing: Row(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Container(
                            padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 4),
                            decoration: BoxDecoration(
                              color: deptPercent == 100 ? AppTheme.greenBg : AppTheme.surfaceBg,
                              borderRadius: BorderRadius.circular(8),
                            ),
                            child: Text(
                              '$deptPercent%',
                              style: TextStyle(
                                fontWeight: FontWeight.bold,
                                fontSize: 12,
                                color: deptPercent == 100 ? AppTheme.greenSuccess : AppTheme.primaryMaroon,
                              ),
                            ),
                          ),
                          const SizedBox(width: 4),
                          const Icon(Icons.arrow_forward_ios, size: 12, color: AppTheme.textMuted),
                        ],
                      ),
                      onTap: () => onSelectDepartment(dept.id),
                    ),
                  );
                },
              ),
            ],
          ],
        ),
      ),
    );
  }

  Widget _buildQuickAction(
    BuildContext context, {
    required String title,
    required String subtitle,
    required IconData icon,
    required Color color,
    required VoidCallback onTap,
  }) {
    return Expanded(
      child: InkWell(
        onTap: onTap,
        borderRadius: BorderRadius.circular(16),
        child: Container(
          padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 12),
          decoration: BoxDecoration(
            color: Colors.white,
            borderRadius: BorderRadius.circular(16),
            border: Border.all(color: color.withAlpha(40)),
            boxShadow: AppTheme.cardShadow,
          ),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Container(
                padding: const EdgeInsets.all(8),
                decoration: BoxDecoration(
                  color: color.withAlpha(20),
                  borderRadius: BorderRadius.circular(10),
                ),
                child: Icon(icon, color: color, size: 20),
              ),
              const SizedBox(height: 8),
              Text(title, style: TextStyle(fontWeight: FontWeight.bold, fontSize: 12, color: color)),
              const SizedBox(height: 2),
              Text(subtitle, style: const TextStyle(fontSize: 10, color: AppTheme.textMuted), maxLines: 1, overflow: TextOverflow.ellipsis),
            ],
          ),
        ),
      ),
    );
  }

  Widget _buildModernStatCard(String title, String value, IconData icon, Color color, Color bgColor) {
    return Expanded(
      child: Container(
        padding: const EdgeInsets.all(12),
        decoration: BoxDecoration(
          color: Colors.white,
          borderRadius: BorderRadius.circular(16),
          border: Border.all(color: color.withAlpha(40)),
          boxShadow: AppTheme.cardShadow,
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Container(
              padding: const EdgeInsets.all(6),
              decoration: BoxDecoration(
                color: bgColor,
                borderRadius: BorderRadius.circular(8),
              ),
              child: Icon(icon, color: color, size: 18),
            ),
            const SizedBox(height: 8),
            Text(value, style: TextStyle(fontSize: 20, fontWeight: FontWeight.bold, color: color)),
            const SizedBox(height: 2),
            Text(
              title,
              style: const TextStyle(fontSize: 10, color: AppTheme.textSecondary, fontWeight: FontWeight.w600),
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
            ),
          ],
        ),
      ),
    );
  }
}
