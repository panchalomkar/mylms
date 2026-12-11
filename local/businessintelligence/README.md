# Business Intelligence (local_businessintelligence)

Executive KPI ribbon + eight BI report cards with Organization → Department → Designation → Learner drill-down.
All filtering is AJAX (`local_businessintelligence_get_dashboard`, `local_businessintelligence_get_drilldown`) – no page reloads.

Install: copy this folder to `local/businessintelligence`, visit Site administration → Notifications.
Open: Site administration → Reports → Business Intelligence (`/local/businessintelligence/index.php`).
Capability: `local/businessintelligence:view` (managers + site admins).
Settings: Site administration → Plugins → Local plugins → Business Intelligence settings.

## Data sources
| KPI / report | Source |
|---|---|
| Total / active learners | user (not deleted/suspended, admins & guest excluded), logstore_standard_log |
| Completion rate, overdue, learning progress | user_enrolments (teachers excluded), course_completions, user_lastaccess; due = enrolment end or course end date |
| Learning paths | learningpaths, learningpath_courses (required + course_active), learningpath_users, learningpath_cohorts |
| Sessions, hours, attendance, no-shows, trainers | ILT (`<iltmodule>_sessions_dates`, `_signups`, `_signups_status`, `_session_roles`), zoom_meeting_details / zoom_meeting_participants, googlemeet_events |
| Competencies assessed, skill gap | local_skillgap_score (status competent / moderate / needs_improvement) |
| OJT ratings | core competency ratings (competency_usercomp) |
| AI role play | airoleplay_session (status = completed – every attempt counts) |

## Filters
Profile field short names (configurable): `department`, `designation`, `branchname`, `reportingmanager` (value = manager e-mail,
optional `reportingmanager:` prefix), `trainertype` (contains "guest"/"external" → guest trainer).
Competency filter = learners with a Skill Gap result for that competency.
Missing source plugins are detected at runtime and simply show 0.

## Changelog
**1.9.1** – Report exports and *Send over Email*. Every dashboard card has a ⋮ menu (Export to PDF, Export to CSV,
Send over Email); report pages get an *Email* button next to CSV / PDF. PDF and CSV files are built on the server with
the report title, the level on screen, the generation time, the applied filters, the summary figures and the table.
*Send over Email* sends the report now or on a schedule (daily, weekly on a chosen day, or monthly on a chosen date,
at a chosen time in the sender's time zone) as a PDF or CSV attachment with an HTML summary e-mail. Schedules can be
edited, paused and deleted from the *Scheduled Reports* tab; the scheduled task `send_scheduled_reports` (every 5
minutes) sends the ones that are due. New capability `local/businessintelligence:emailreports` (Manager by default).
Charts: PDF, Excel (.xlsx) and the e-mail show every chart of the report (funnel, donut, trend, bars, ratings,
weak competencies) in the dashboard colours above its data; CSV stays plain data. The format pill and the attachment
name in the e-mail are download links (random-token links, kept 90 days).

**1.8.7** – Date range filter now has a *Custom Range* option with a calendar picker (start/end date, quick selections);
all report pages, KPIs, trends, drill-downs and CSV exports follow the chosen period. Entities such as `&amp;` are no
longer shown in popups, tables, charts, filters or exports.
