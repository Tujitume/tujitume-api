## Analytics and closing monitoring (S12)

### F-1200 · Medium · BUG · "Milestone progress" shows 33.3% when every milestone is finished
- **Step:** S12.1b (KNOWN: `average_it_progress` 33.3; impact `operational_completion` and `milestones_done` the same).
- **Actual:** the M&E analytics count only milestones with status `completed` (`ProgramMonitoringAnalyticsService.php:29, 38-39, 143-150`). An approved completion report sets `completion_approved` (M1, M2), so they are not counted. The program analytics do the opposite: `operations.milestones.completed` counts only `completion_approved` (`Misc/AnalyticsController.php:443`).
- **Suggested fix:** use `ProgramMilestone::isFinished()` in both places.

### F-1201 · Low · BUG · False warnings in the monitoring overview
- **Step:** S12.1c (KNOWN).
- **Actual:**
  - "Budget variance … for 2 milestone(s)" is raised for every milestone whose status is not `completed`, including finished ones (`ProgramMonitoringAnalyticsService.php:60-94`).
  - "Deadline recommendation: 1 checkpoint deadline(s) approaching within 7 days" is raised for CP3, which is 2 days **overdue**: `diffInDays` is absolute.
- **Suggested fix:** compare budget to spend for the variance; count only future due dates for the deadline warning.

### F-1202 · Medium · BUG · The KPI chart averages a KPI over checkpoints that never reported it
- **Step:** S12.1e (KNOWN: Jobs created 6, not 12), S12.1f (today).
- **Actual:** each KPI is averaged over every checkpoint that tracks it, counting a missing value as 0 (CP3 is open), and the target is always 100 (`ProgramMonitoringAnalyticsService.php:169-185`). It reads only `[{kpi, value}]` with plain-string KPI names; the frontend's `{name, unit, target, actual}` shape gives 0.
- **Suggested fix:** use the latest reported value per KPI and the KPI's own target.

### F-1203 · Medium · BUG · Program analytics leave out the money of applications in monitoring
- **Step:** S12.2b (KNOWN: 2,900,000 instead of 3,850,000). S12.3b passes once APP-001 is completed.
- **Actual:** `summary.awarded_amount` sums only `awarded` and `completed` (`Misc/AnalyticsController.php:135`), while `summary.awarded` counts `in_monitoring` too.
- **Suggested fix:** use `ApplicationCompletion::FUNDED` for both.

### Notes
- **Access:** the monitoring analytics answer only the program creator and the applicant; a team editor gets 403 (S12.1g). Other screens let team members in, so an editor sees the deal room but not its analytics.
- **Close monitoring (S12.3):** completes APP-001 with CP3 still pending; the note is validated but not stored. The applicant gets "Your program is complete". NEG-24: applicant and viewer 403, open milestones 422, closing twice 422.
- **Dashboard:** `funding.disbursed` is the wallet total (180: reviewer C's 100 in S6 and the 80 site visit); escrow payouts are not in it (F-904).
