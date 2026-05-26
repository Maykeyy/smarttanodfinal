You are a senior full-stack engineer.

Generate a complete production-ready system called:

# SmartTanod – Barangay Incident Monitoring System

Tech Stack (STRICT REQUIREMENTS):

* Backend: Vanilla PHP 8+
* Database: MySQL(PDO)
* Frontend: Vanilla JavaScript (NO frameworks)
* Styling: TailwindCSS (CDN)
* Charts: Chart.js (CDN)
* Maps: Leaflet.js (OpenStreetMap)
* No Laravel
* No Node
* No React
* No Composer
* No external PHP libraries

The system must be clean, modular, secure, and follow best practices.

---

#  SYSTEM ROLES

There are only 2 roles:

* admin
* clerk

Signup:

* Anyone who signs up becomes a "clerk" automatically.
* Password must be hashed using password_hash().
* admin is default to admin or admin@gmail.com and the password 123123

Login:

* Secure login using PHP sessions.
* Prevent SQL injection using prepared statements.
* Implement CSRF protection.
* Redirect after login to dashboard.

---

# FOLDER STRUCTURE

please generate a clean and simple codebase structure

#  DATABASE SCHEMA

Generate full SQL schema.

Tables required:

users

* id
* name
* email
* password
* role (clerk)
* created_at

zones

* id
* name
* direction

tanods

* id
* name
* zone_id
* status

incidents

* id (auto generate like INC-2025-001)
* category
* description
* zone_id
* street
* latitude
* longitude
* priority (Low/Medium/High/Urgent)
* status (Pending/In Progress/Resolved)
* assigned_tanod_id
* created_at

patrols

* id
* zone_id
* tanod_id
* start_time
* end_time
* date
* auto_generated (boolean)

evidence

* id
* incident_id
* file_path
* file_type
* uploaded_by
* created_at

---

#  DASHBOARD REQUIREMENTS

After login, redirect to dashboard showing:

Statistics:

* Total Incidents
* Resolved Rate (%)
* Avg Response Time
* Zone Coverage %
* Active Patrols count

Include:

* Recent Incidents table
* Active Patrols table
* Zone Overview with Leaflet map
* Quick Actions:

  * New Incident
  * Schedule Patrol
  * Kiosk Mode

All stats must be dynamically computed using SQL.

---

#  INCIDENT MODULE

Features:

* Create incident with:

  * Category
  * Zone
  * Street
  * Priority
  * Description
  * Leaflet map picker (lat/lng saved)
* Edit incident
* Assign tanod
* Filter by:

  * Category
  * Zone
  * Status
* Search input
* Pagination (20 per page)
* Proper validation
* Use prepared statements

Incident ID format:
INC-{YEAR}-{AUTO_INCREMENT_PADDED_3}

---

#  PATROL MODULE

Calendar view:

* Month / Week / Day toggle
* Show patrol schedules
* Detect schedule conflicts
* Highlight conflicts in red
* Auto-generate patrol schedule evenly distributing tanods per zone

Legend:

* Auto-generated
* Conflicts
* Zone A (Northern)
* Zone B (Eastern)
* Zone C (Southern)
* Zone D (Western)

---

#  EVIDENCE MODULE

* Upload files (images, videos, pdf)
* Validate file type
* Store in /uploads
* Link to incident
* View / Download
* Filter by:

  * Incident ID
  * Date
  * Uploaded by

---

#  REPORTS MODULE

Generate:

1. Monthly Summary
2. Tanod Performance
3. Incident Trends

Include:

* Chart.js charts
* Export PDF (simple PHP generated)
* Show:

  * Total Incidents
  * Resolved
  * Pending
  * Response Rate
  * Category breakdown with percentages

---

# SECURITY REQUIREMENTS

Must include:

* Password hashing
* Prepared statements
* Session regeneration on login
* Role-based access control
* File upload validation
* .htaccess to block direct access to config
* XSS prevention (htmlspecialchars)

---

#  UI REQUIREMENTS

* Clean Tailwind layout
* Sidebar navigation
* Responsive design
* Professional dashboard
* Icons (Heroicons CDN allowed)
* Use consistent UI across modules

---

# OUTPUT FORMAT

Generate:

1. Full database.sql
2. Every PHP file fully written
3. No pseudo-code
4. No explanations
5. Complete working system

Code must be clean and organized.