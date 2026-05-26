/**
 * SmartTanod — Internationalization (i18n) Module
 * Supports English (en) and Tagalog (tl).
 * Uses data-i18n attributes on elements to swap text.
 * Persists language choice in localStorage.
 */
const SmartTanodI18n = (function () {
    const translations = {
        // ─── Sidebar Navigation ───
        'nav.dashboard': { en: 'Dashboard', tl: 'Dashboard' },
        'nav.blotter_incident': { en: 'Blotter & Incident', tl: 'Blotter at Insidente' },
        'nav.patrols': { en: 'Patrols', tl: 'Pagpapatrulya' },
        'nav.tanods': { en: 'Tanods', tl: 'Mga Tanod' },
        'nav.evidence': { en: 'Evidence', tl: 'Ebidensya' },
        'nav.reports': { en: 'Reports', tl: 'Mga Ulat' },
        'nav.settings': { en: 'Settings', tl: 'Mga Setting' },
        'nav.approvals': { en: 'Approvals', tl: 'Mga Pag-apruba' },
        'nav.users': { en: 'Users', tl: 'Mga Gumagamit' },
        'nav.main_menu': { en: 'Main Menu', tl: 'Pangunahing Menu' },
        'nav.management': { en: 'Management', tl: 'Pamamahala' },
        'nav.logout': { en: 'Logout', tl: 'Mag-logout' },

        // ─── Roles ───
        'role.super_admin': { en: 'Super Admin', tl: 'Super Admin' },
        'role.barangay_admin': { en: 'Barangay Admin', tl: 'Admin ng Barangay' },
        'role.clerk': { en: 'Clerk', tl: 'Klerk' },

        // ─── Common Buttons ───
        'btn.filter': { en: 'Filter', tl: 'Salain' },
        'btn.reset': { en: 'Reset', tl: 'I-reset' },
        'btn.save': { en: 'Save', tl: 'I-save' },
        'btn.cancel': { en: 'Cancel', tl: 'Kanselahin' },
        'btn.delete': { en: 'Delete', tl: 'Tanggalin' },
        'btn.edit': { en: 'Edit', tl: 'I-edit' },
        'btn.view': { en: 'View', tl: 'Tingnan' },
        'btn.download': { en: 'Download', tl: 'I-download' },
        'btn.submit': { en: 'Submit', tl: 'Isumite' },
        'btn.close': { en: 'Close', tl: 'Isara' },
        'btn.confirm': { en: 'Confirm', tl: 'Kumpirmahin' },
        'btn.search': { en: 'Search', tl: 'Maghanap' },
        'btn.clear': { en: 'Clear', tl: 'Linisin' },
        'btn.export_pdf': { en: 'Export PDF', tl: 'I-export PDF' },
        'btn.generate': { en: 'Generate', tl: 'Bumuo' },
        'btn.add': { en: 'Add', tl: 'Idagdag' },
        'btn.new_incident': { en: 'New Incident', tl: 'Bagong Insidente' },
        'btn.new_blotter': { en: 'New Blotter', tl: 'Bagong Blotter' },
        'btn.update_record': { en: 'Update', tl: 'I-update' },
        'btn.export': { en: 'Export', tl: 'I-export' },
        'btn.back': { en: 'Back', tl: 'Bumalik' },
        'btn.approve': { en: 'Approve', tl: 'Aprubahan' },
        'btn.reject': { en: 'Reject', tl: 'Tanggihan' },
        'btn.upload': { en: 'Upload', tl: 'I-upload' },

        // ─── Table Headers ───
        'th.id': { en: 'ID', tl: 'ID' },
        'th.title': { en: 'Title', tl: 'Pamagat' },
        'th.category': { en: 'Category', tl: 'Kategorya' },
        'th.status': { en: 'Status', tl: 'Katayuan' },
        'th.priority': { en: 'Priority', tl: 'Priyoridad' },
        'th.date': { en: 'Date', tl: 'Petsa' },
        'th.zone': { en: 'Zone', tl: 'Zona' },
        'th.barangay': { en: 'Barangay', tl: 'Barangay' },
        'th.actions': { en: 'Actions', tl: 'Aksyon' },
        'th.name': { en: 'Name', tl: 'Pangalan' },
        'th.mobile': { en: 'Mobile', tl: 'Mobile' },
        'th.address': { en: 'Address', tl: 'Adres' },
        'th.complainant': { en: 'Complainant', tl: 'Nagrereklamo' },
        'th.respondent': { en: 'Respondent', tl: 'Respondente' },
        'th.assigned': { en: 'Assigned', tl: 'Nakatalaga' },
        'th.email': { en: 'Email', tl: 'Email' },
        'th.role': { en: 'Role', tl: 'Tungkulin' },
        'th.created': { en: 'Created', tl: 'Ginawa' },
        'th.type': { en: 'Type', tl: 'Uri' },
        'th.requested_by': { en: 'Requested By', tl: 'Hiniling ni' },
        'th.reason': { en: 'Reason', tl: 'Dahilan' },

        // ─── Filter Labels ───
        'filter.all_categories': { en: 'All Categories', tl: 'Lahat ng Kategorya' },
        'filter.all_status': { en: 'All Status', tl: 'Lahat ng Katayuan' },
        'filter.all_dates': { en: 'All Dates', tl: 'Lahat ng Petsa' },
        'filter.all_barangays': { en: 'All Barangays', tl: 'Lahat ng Barangay' },
        'filter.this_week': { en: 'This Week', tl: 'Ngayong Linggo' },
        'filter.this_month': { en: 'This Month', tl: 'Ngayong Buwan' },
        'filter.this_year': { en: 'This Year', tl: 'Ngayong Taon' },
        'filter.search': { en: 'Search...', tl: 'Maghanap...' },
        'filter.search_incidents': { en: 'Search incidents...', tl: 'Maghanap ng insidente...' },
        'filter.all_priorities': { en: 'All Priorities', tl: 'Lahat ng Priyoridad' },
        'filter.all_zones': { en: 'All Zones', tl: 'Lahat ng Zona' },

        // ─── Status Values ───
        'status.pending': { en: 'Pending', tl: 'Nakabinbin' },
        'status.in_progress': { en: 'In Progress', tl: 'Isinasagawa' },
        'status.resolved': { en: 'Resolved', tl: 'Nalutas' },

        // ─── Priority Values ───
        'priority.low': { en: 'Low', tl: 'Mababa' },
        'priority.moderate': { en: 'Moderate', tl: 'Katamtaman' },
        'priority.high': { en: 'High', tl: 'Mataas' },
        'priority.urgent': { en: 'Urgent', tl: 'Agarang' },

        // ─── Page Titles ───
        'page.dashboard': { en: 'Dashboard', tl: 'Dashboard' },
        'page.incidents': { en: 'Blotter and Incident', tl: 'Blotter at Insidente' },
        'page.patrols': { en: 'Patrol Schedule', tl: 'Iskedyul ng Pagpapatrulya' },
        'page.evidence': { en: 'Evidence', tl: 'Ebidensya' },
        'page.reports': { en: 'Reports', tl: 'Mga Ulat' },
        'page.tanods': { en: 'Tanods Management', tl: 'Pamamahala ng Tanod' },
        'page.settings': { en: 'Settings', tl: 'Mga Setting' },
        'page.approvals': { en: 'Approvals', tl: 'Mga Pag-apruba' },
        'page.users': { en: 'Users', tl: 'Mga Gumagamit' },

        // ─── Dashboard ───
        'dash.total_incidents': { en: 'Total Incidents', tl: 'Kabuuang Insidente' },
        'dash.resolved_rate': { en: 'Resolution Rate', tl: 'Rate ng Resolusyon' },
        'dash.avg_response': { en: 'Avg Response', tl: 'Avg na Tugon' },
        'dash.zone_coverage': { en: 'Zone Coverage', tl: 'Saklaw ng Zona' },
        'dash.active_patrols': { en: 'Active Patrols', tl: 'Aktibong Pagpapatrulya' },
        'dash.recent_incidents': { en: 'Recent Incidents', tl: 'Kamakailang Insidente' },
        'dash.todays_patrols': { en: "Today's Patrols", tl: 'Pagpapatrulya Ngayon' },
        'dash.view_all': { en: 'View All', tl: 'Tingnan Lahat' },
        'dash.new_incident': { en: 'New Incident', tl: 'Bagong Insidente' },
        'dash.schedule_patrol': { en: 'Schedule Patrol', tl: 'Iskedyul ng Pagpapatrulya' },
        'dash.heatmap': { en: 'Risk Heatmap', tl: 'Mapa ng Panganib' },

        // ─── Dashboard Predictive Analytics ───
        'dash.predictive_title': { en: 'Predictive Analytics', tl: 'Predictive Analytics' },
        'dash.predictive_subtitle': { en: 'Algorithm-based daily incident forecasting — SMA + Weighted Scoring + Temporal Analysis', tl: 'Algorithm-based na pang-araw-araw na pagtataya ng insidente — SMA + Weighted Scoring + Temporal Analysis' },
        'dash.avg_daily': { en: 'Avg Daily', tl: 'Avg Araw-araw' },
        'dash.yesterday': { en: 'Yesterday', tl: 'Kahapon' },
        'dash.tomorrow_forecast': { en: "Tomorrow's Forecast", tl: 'Pagtataya Bukas' },
        'dash.trend': { en: 'Trend (7-day SMA)', tl: 'Trend (7-araw SMA)' },
        'dash.model_accuracy': { en: 'Algorithm Accuracy', tl: 'Katumpakan ng Algorithm' },
        'dash.forecast_chart_title': { en: 'Daily Incident Trend & 7-Day Forecast', tl: 'Araw-araw na Trend ng Insidente at 7-Araw na Pagtataya' },
        'dash.predicted_vs_actual': { en: '7-Day Forecast Comparison', tl: 'Paghahambing ng 7-Araw na Pagtataya' },
        'dash.key_insights': { en: 'Key Insights', tl: 'Mahahalagang Kaalaman' },
        'dash.peak_risk_hours': { en: 'Peak Risk Hours', tl: 'Oras ng Pinakamataas na Panganib' },
        'dash.meets_forecast': { en: 'Meets forecast', tl: 'Natugunan ang pagtataya' },
        'dash.exceeds_forecast': { en: 'Exceeds forecast', tl: 'Lumampas sa pagtataya' },
        'dash.below_forecast': { en: 'Below forecast', tl: 'Mas mababa sa pagtataya' },

        // ─── Incident / Blotter ───
        'incident.management': { en: 'Management', tl: 'Pamamahala' },
        'incident.blotter': { en: 'Blotter', tl: 'Blotter' },
        'incident.incident': { en: 'Incident', tl: 'Insidente' },
        'incident.report_preview': { en: 'Report Preview', tl: 'Preview ng Ulat' },
        'incident.download_pdf': { en: 'Download PDF', tl: 'I-download PDF' },
        'incident.download_word': { en: 'Download Word', tl: 'I-download Word' },
        'incident.export_docx': { en: 'Export DOCX', tl: 'I-export DOCX' },
        'incident.no_records': { en: 'No records found.', tl: 'Walang nahanap na rekord.' },

        // ─── Form Labels ───
        'form.title': { en: 'Title', tl: 'Pamagat' },
        'form.category': { en: 'Category *', tl: 'Kategorya *' },
        'form.date_of_incident': { en: 'Date of Incident', tl: 'Petsa ng Insidente' },
        'form.time_of_incident': { en: 'Time of Incident', tl: 'Oras ng Insidente' },
        'form.priority': { en: 'Priority *', tl: 'Priyoridad *' },
        'form.status': { en: 'Status *', tl: 'Katayuan *' },
        'form.street': { en: 'Street / Location', tl: 'Kalye / Lokasyon' },
        'form.assign_tanod': { en: 'Assign Tanod', tl: 'Italaga ang Tanod' },
        'form.description': { en: 'Description', tl: 'Deskripsyon' },
        'form.details_heading': { en: 'Details', tl: 'Mga Detalye' },
        'form.blotter_info': { en: 'Blotter Information', tl: 'Impormasyon ng Blotter' },
        'form.incident_info': { en: 'Incident Information', tl: 'Impormasyon ng Insidente' },
        'form.location': { en: 'Location (Click on map to set)', tl: 'Lokasyon (Mag-click sa mapa upang itakda)' },
        'form.complainant_name': { en: 'Complainant Name', tl: 'Pangalan ng Nagrereklamo' },
        'form.complainant_addr': { en: 'Complainant Address', tl: 'Adres ng Nagrereklamo' },
        'form.respondent_name': { en: 'Respondent Name', tl: 'Pangalan ng Respondente' },
        'form.respondent_addr': { en: 'Respondent Address', tl: 'Adres ng Respondente' },
        'form.settlement': { en: 'Settlement Details', tl: 'Detalye ng Kasunduan' },
        'form.blotter_type': { en: 'Blotter Type', tl: 'Uri ng Blotter' },
        'form.responding_unit': { en: 'Responding Unit', tl: 'Responding Unit' },
        'form.num_victims': { en: 'Number of Victims', tl: 'Bilang ng mga Biktima' },

        // ─── View Page ───
        'view.incident_details': { en: 'Incident Details', tl: 'Mga Detalye ng Insidente' },
        'view.evidence': { en: 'Evidence', tl: 'Ebidensya' },
        'view.timeline': { en: 'Timeline', tl: 'Timeline' },
        'view.location': { en: 'Location', tl: 'Lokasyon' },
        'view.created': { en: 'Created', tl: 'Ginawa' },
        'view.resolved': { en: 'Resolved', tl: 'Nalutas' },
        'view.converted': { en: 'Converted', tl: 'Na-convert' },
        'view.no_evidence': { en: 'No evidence uploaded yet.', tl: 'Wala pang na-upload na ebidensya.' },
        'view.deletion_requested': { en: 'Deletion Requested', tl: 'Hiniling ang Pagtanggal' },

        // ─── Evidence ───
        'evidence.upload': { en: 'Drop files here or click to upload evidence', tl: 'Mag-drop ng files dito o mag-click upang mag-upload ng ebidensya' },
        'evidence.select_incident': { en: 'Select incident *', tl: 'Pumili ng insidente *' },
        'evidence.files': { en: 'Evidence Files', tl: 'Mga File ng Ebidensya' },
        'evidence.no_files': { en: 'No evidence files found.', tl: 'Walang nahanap na ebidensya.' },
        'evidence.search': { en: 'Search by Incident ID...', tl: 'Maghanap gamit ang Incident ID...' },

        // ─── Reports ───
        'report.monthly': { en: 'Monthly Summary', tl: 'Buod ng Buwan' },
        'report.tanod': { en: 'Tanod Performance', tl: 'Performance ng Tanod' },
        'report.trend': { en: 'Incident Trend', tl: 'Trend ng Insidente' },
        'report.total_incidents': { en: 'Total Incidents', tl: 'Kabuuang Insidente' },
        'report.resolved': { en: 'Resolved', tl: 'Nalutas' },
        'report.pending': { en: 'Pending', tl: 'Nakabinbin' },
        'report.resolution_rate': { en: 'Resolution Rate', tl: 'Rate ng Resolusyon' },
        'report.export_docx': { en: 'Export DOCX', tl: 'I-export DOCX' },
        'report.date_range': { en: 'Date Range', tl: 'Saklaw ng Petsa' },
        'report.generate_report': { en: 'Generate Report', tl: 'Bumuo ng Ulat' },
        'report.yearly': { en: 'Yearly Summary', tl: 'Buod ng Taon' },
        'report.by_category': { en: 'Incidents by Category', tl: 'Insidente ayon sa Kategorya' },
        'report.status_dist': { en: 'Status Distribution', tl: 'Distribusyon ng Katayuan' },
        'report.priority_breakdown': { en: 'Priority Breakdown', tl: 'Breakdown ng Priyoridad' },
        'report.zone_risk': { en: 'Zone Risk Distribution', tl: 'Distribusyon ng Panganib ng Zona' },
        'report.key_insights': { en: 'Key Insights', tl: 'Mga Pangunahing Insight' },
        'report.total_incidents': { en: 'Total Incidents', tl: 'Kabuuang Insidente' },
        'report.resolved': { en: 'Resolved', tl: 'Naresolba' },
        'report.pending': { en: 'Pending', tl: 'Nakabinbin' },
        'report.resolution_rate': { en: 'Resolution Rate', tl: 'Rate ng Resolusyon' },
        'report.monthly': { en: 'Monthly Summary', tl: 'Buod ng Buwan' },
        'report.tanod': { en: 'Tanod Performance', tl: 'Performance ng Tanod' },
        'report.trend': { en: 'Incident Trend', tl: 'Trend ng Insidente' },

        // ─── Patrols ───
        'patrol.generate': { en: 'Generate Schedule', tl: 'Bumuo ng Iskedyul' },
        'patrol.finalize': { en: 'Finalize', tl: 'Tapusin' },
        'patrol.unfinalize': { en: 'Unfinalize', tl: 'I-unfinalize' },
        'patrol.reset': { en: 'Reset Schedule', tl: 'I-reset ang Iskedyul' },
        'patrol.manual': { en: 'Manual Schedule', tl: 'Manual na Iskedyul' },
        'patrol.schedule_title': { en: 'Patrol Schedule', tl: 'Iskedyul ng Pagpapatrulya' },
        'patrol.zone_priority': { en: 'Zone Priority', tl: 'Priyoridad ng Zona' },
        'patrol.time_slot': { en: 'Time Slot', tl: 'Oras' },
        'patrol.assigned_tanod': { en: 'Assigned Tanod', tl: 'Nakatalaga na Tanod' },
        'patrol.high_risk': { en: 'High Risk', tl: 'Mataas na Panganib' },
        'patrol.moderate_risk': { en: 'Moderate Risk', tl: 'Katamtamang Panganib' },
        'patrol.low_risk': { en: 'Low Risk', tl: 'Mababang Panganib' },
        'patrol.export_csv': { en: 'Export CSV', tl: 'I-export CSV' },
        'patrol.export_pdf': { en: 'Export PDF', tl: 'I-export PDF' },
        'patrol.no_schedule': { en: 'No patrol schedule generated yet.', tl: 'Wala pang nabuong iskedyul ng pagpapatrulya.' },
        'patrol.select_month': { en: 'Select Month', tl: 'Pumili ng Buwan' },
        'patrol.tanod': { en: 'Tanod', tl: 'Tanod' },
        'patrol.zone': { en: 'Zone', tl: 'Zona' },
        'patrol.shift': { en: 'Shift', tl: 'Shift' },

        // ─── Settings ───
        'settings.general': { en: 'General Settings', tl: 'Pangkalahatang Setting' },
        'settings.barangay_name': { en: 'Barangay Name', tl: 'Pangalan ng Barangay' },
        'settings.captain_name': { en: "Captain's Name", tl: 'Pangalan ng Kapitan' },
        'settings.contact': { en: 'Contact Number', tl: 'Numero ng Kontak' },
        'settings.address': { en: 'Address', tl: 'Adres' },
        'settings.logo': { en: 'Barangay Logo', tl: 'Logo ng Barangay' },
        'settings.boundary': { en: 'Barangay Boundary', tl: 'Hangganan ng Barangay' },
        'settings.zones': { en: 'Zone Management', tl: 'Pamamahala ng Zona' },
        'settings.save_changes': { en: 'Save Changes', tl: 'I-save ang mga Pagbabago' },

        // ─── Page Titles ───
        'page.settings': { en: 'Barangay Settings', tl: 'Mga Setting ng Barangay' },

        // ─── Evidence ───
        'evidence.upload': { en: 'Drop files here or click to upload evidence', tl: 'Mag-drop ng files dito o mag-click para mag-upload ng ebidensya' },
        'evidence.files': { en: 'Evidence Files', tl: 'Mga File ng Ebidensya' },
        'evidence.no_files': { en: 'No evidence files found', tl: 'Walang nahanap na file ng ebidensya' },

        // ─── Export ───
        'btn.export_docx': { en: 'Export DOCX', tl: 'I-export DOCX' },

        // ─── Users ───
        'users.add_user': { en: 'Create New User', tl: 'Gumawa ng Bagong Gumagamit' },
        'users.edit_user': { en: 'Edit User', tl: 'I-edit ang Gumagamit' },
        'users.delete_user': { en: 'Delete User', tl: 'Tanggalin ang Gumagamit' },
        'users.no_users': { en: 'No users found.', tl: 'Walang nahanap na gumagamit.' },

        // ─── Approvals ───
        'approvals.pending': { en: 'Pending Approvals', tl: 'Nakabibing Pag-apruba' },
        'approvals.approved': { en: 'Approved', tl: 'Naaprubahan' },
        'approvals.rejected': { en: 'Rejected', tl: 'Tinanggihan' },
        'approvals.no_requests': { en: 'No pending requests.', tl: 'Walang nakabibing kahilingan.' },
        'approvals.deletion': { en: 'Deletion Request', tl: 'Kahilingan ng Pagtanggal' },

        // ─── Tanods ───
        'tanods.add': { en: 'Add Tanod', tl: 'Magdagdag ng Tanod' },
        'tanods.edit': { en: 'Edit Tanod', tl: 'I-edit ang Tanod' },
        'tanods.active': { en: 'Active', tl: 'Aktibo' },
        'tanods.inactive': { en: 'Inactive', tl: 'Hindi Aktibo' },
        'tanods.duty_hours': { en: 'Duty Hours', tl: 'Oras ng Tungkulin' },
        'tanods.no_tanods': { en: 'No tanods found.', tl: 'Walang nahanap na tanod.' },
        'tanods.add_tanod': { en: 'Add New Tanod', tl: 'Magdagdag ng Bagong Tanod' },
        'tanods.edit_tanod': { en: 'Edit Tanod', tl: 'I-edit ang Tanod' },
        'tanods.mobile': { en: 'Mobile', tl: 'Mobile' },
        'tanods.address': { en: 'Address', tl: 'Adres' },

        // ─── Map Controls ───
        'map.satellite': { en: 'Satellite', tl: 'Satellite' },
        'map.street': { en: 'Street', tl: 'Kalye' },
        'map.full_map': { en: 'Full Map', tl: 'Buong Mapa' },
        'map.barangay_view': { en: 'Barangay View', tl: 'View ng Barangay' },
        'map.high': { en: 'High', tl: 'Mataas' },
        'map.moderate': { en: 'Moderate', tl: 'Katamtaman' },
        'map.low': { en: 'Low', tl: 'Mababa' },

        // ─── Flash Messages ───
        'flash.saved': { en: 'Changes saved successfully.', tl: 'Matagumpay na na-save ang mga pagbabago.' },
        'flash.deleted': { en: 'Record deleted.', tl: 'Natanggal ang rekord.' },
        'flash.error': { en: 'An error occurred.', tl: 'May naganap na error.' },
        'flash.updated': { en: 'Updated successfully.', tl: 'Matagumpay na na-update.' },

        // ─── Language Toggle ───
        'lang.english': { en: 'English', tl: 'English' },
        'lang.tagalog': { en: 'Tagalog', tl: 'Tagalog' },

        // ─── Auth ───
        'auth.login': { en: 'Sign In', tl: 'Mag-sign In' },
        'auth.signup': { en: 'Sign Up', tl: 'Mag-sign Up' },
        'auth.email': { en: 'Email Address', tl: 'Email Address' },
        'auth.password': { en: 'Password', tl: 'Password' },
        'auth.remember': { en: 'Remember me', tl: 'Tandaan ako' },
        'auth.forgot': { en: 'Forgot password?', tl: 'Nakalimutan ang password?' },
        'auth.no_account': { en: "Don't have an account?", tl: 'Wala pang account?' },
        'auth.has_account': { en: 'Already have an account?', tl: 'Mayroon nang account?' },
    };

    let currentLang = 'en';

    function init() {
        currentLang = localStorage.getItem('smarttanod_lang') || 'en';
        applyTranslations();
        updateToggleUI();
    }

    function switchLanguage(lang) {
        if (lang !== 'en' && lang !== 'tl') return;
        currentLang = lang;
        localStorage.setItem('smarttanod_lang', lang);
        applyTranslations();
        updateToggleUI();
    }

    function toggle() {
        switchLanguage(currentLang === 'en' ? 'tl' : 'en');
    }

    function t(key) {
        const entry = translations[key];
        if (!entry) return key;
        return entry[currentLang] || entry['en'] || key;
    }

    function getLang() {
        return currentLang;
    }

    function applyTranslations() {
        document.querySelectorAll('[data-i18n]').forEach(el => {
            const key = el.getAttribute('data-i18n');
            const entry = translations[key];
            if (!entry) return;
            const text = entry[currentLang] || entry['en'];
            if (text !== undefined) {
                if (el.tagName === 'INPUT' && (el.type === 'text' || el.type === 'search')) {
                    el.placeholder = text;
                } else if (el.tagName === 'OPTION') {
                    el.textContent = text;
                } else {
                    // Preserve child elements (like icons, badges) by only changing text nodes
                    const childNodes = Array.from(el.childNodes);
                    let foundText = false;
                    for (const node of childNodes) {
                        if (node.nodeType === Node.TEXT_NODE && node.textContent.trim()) {
                            node.textContent = ' ' + text + '\n            ';
                            foundText = true;
                            break;
                        }
                    }
                    if (!foundText) {
                        // If no text node found and no child elements, set textContent
                        if (el.children.length === 0) {
                            el.textContent = text;
                        }
                    }
                }
            }
        });
    }

    function updateToggleUI() {
        const btn = document.getElementById('langToggleBtn');
        if (!btn) return;
        const enLabel = btn.querySelector('.lang-en');
        const tlLabel = btn.querySelector('.lang-tl');
        if (enLabel) enLabel.classList.toggle('font-bold', currentLang === 'en');
        if (tlLabel) tlLabel.classList.toggle('font-bold', currentLang === 'tl');
        // Update toggle dot position
        const dot = btn.querySelector('.lang-dot');
        if (dot) {
            dot.style.transform = currentLang === 'tl' ? 'translateX(20px)' : 'translateX(0)';
        }
    }

    return { init, switchLanguage, toggle, t, getLang };
})();

// Auto-initialize when DOM is ready
document.addEventListener('DOMContentLoaded', function () {
    SmartTanodI18n.init();
});
