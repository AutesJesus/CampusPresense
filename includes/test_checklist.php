<?php
/**
 * Test checklist (admin/checklist.php): the team's simulation checklist and data collection, with two kinds of
 * evidence. Manual input: what testers observed and typed in (saved in test_checklist). From the database: counts
 * measured from the stored records for a chosen period, each section with a findings paragraph. Counts only, no names.
 *
 * Each scenario says how it can be evidenced: 'db' (the database measures it), 'both' (the database helps, a tester
 * still observes part of it) or 'manual' (needs people, devices or a stopwatch: shown greyed on the database tab).
 */

const TEST_CHECKLIST_RESULTS = ['' => 'No result yet', 'pass' => 'Pass', 'fail' => 'Fail', 'not_run' => 'Not run', 'na' => 'Not applicable'];
const TEST_CHECKLIST_MAX_DAYS = 92;

/** [section key => [title, sop, prepare, interpretation, scenarios: [id => [title, steps, data required, evidence]]]] */
function test_checklist_sections(): array
{
    return [
        'RFID' => ['RFID verification and scan history', 'SOP 1 and 6',
            'Open the RFID Scanner and Scan History as authorized staff. Prepare registered test accounts A and B, their cards or typed RFID values, an unknown value, and a disabled missing card. Record starting states. Use a test gate reader.',
            'Record actual card presentations separately from detected reads and stored events. Card recognition does not independently prove the holder is the owner.', [
            'RFID-01' => ['Registered card entry', 'Set a registered account to a documented outside baseline. Choose entry and present/type its RFID. Compare the scanner response, new history row and resulting status.', 'Recognition result; direction; timestamp; processing time.', 'both'],
            'RFID-02' => ['Same card exit', 'Start after that account has entered. Choose exit and scan the same card once. Confirm the history direction and resulting outside status.', 'Recorded exit direction; resulting presence status.', 'both'],
            'RFID-03' => ['Unknown card', 'Verify the test RFID is unassigned and has no temporary profile. Scan it once. Locate its result in Scan History and save the evidence.', 'Unrecognized result; correct history record.', 'db'],
            'RFID-04' => ['Disabled missing card', 'Report the test card missing and disable it. Scan it. Inspect the flagged record and any owner notification.', 'Flagged result; applicable notification behavior.', 'db'],
            'RFID-05' => ['Banned account card', 'Ban a synthetic account through authorized management. Scan its linked card. Check that it does not regain recognized access through a temporary profile.', 'Whether recognized access is prevented.', 'both'],
            'RFID-06' => ['Repeated physical taps', 'Define a number of presentations and the intervals between them. Tap the same card at those intervals. Compare presentations, saved rows, directions and repeat-tap analytics.', 'Stored scan count; directions; repeat-tap reporting.', 'both'],
            'RFID-07' => ['Alternate two cards', 'Write the sequence A-entry, B-entry, A-exit, B-exit. Scan in that order. Compare each account\'s rows and final state with the sequence.', 'Independent history and status for each account.', 'both'],
            'RFID-08' => ['Manual entry and exit modes', 'Select manual entry and scan a test card. Select manual exit and scan it again. Compare the two directions with the selected modes.', 'Expected versus recorded direction.', 'manual'],
            'RFID-09' => ['Search and filter history', 'Create records differing in account, reader, time and result. Apply each history filter. Compare the returned set with your ledger, including excluded records.', 'Correct included/excluded records by person, card, reader, date and result.', 'manual'],
            'RFID-10' => ['Typed input versus physical scans', 'Run a defined set of typed RFID submissions. Separately present physical cards and count attempts independently. Report recording success and reader detection as different measures.', 'Software-recording success and physical reader detection, reported separately.', 'manual'],
        ]],
        'TEMP' => ['Temporary RFID profiles', 'SOP 1 and supporting identity workflow',
            'Use an RFID not owned by a registered account. Open Scan History and User Management › Temporary Users. Prepare a synthetic name and school ID, a small valid image, an invalid file, and a registered test account without a card.',
            'Use synthetic identities and sample pictures. Do not treat earlier unknown scans as originally verified events.', [
            'TEMP-01' => ['Add details to an unknown card', 'Scan an unassigned card. Use its temporary-information action in Scan History to save a synthetic name and school ID. Check the saved card association.', 'Saved name; school ID; correct card association.', 'both'],
            'TEMP-02' => ['Create profile without a picture', 'Use Add temporary user for another unassigned card. Enter the required details and leave the photo empty. Save and inspect the profile.', 'Successful save with the optional photograph omitted.', 'db'],
            'TEMP-03' => ['Create profile with a valid picture', 'Open a test temporary profile. Choose the valid picture and save. Reopen the profile and scan its card to inspect the displayed image.', 'Upload success; correct displayed image.', 'both'],
            'TEMP-04' => ['Invalid or oversized picture', 'Record the current profile details. Try the invalid file, then an oversized image separately. Check the error and verify that existing information remains.', 'Rejection; preserved existing details and image.', 'manual'],
            'TEMP-05' => ['Scan the temporary card again', 'Save a temporary identity. Scan its card for a known entry/exit sequence. Compare displayed details and history with the planned events.', 'Displayed identity; correct entry/exit history.', 'db'],
            'TEMP-06' => ['Edit temporary details', 'Open the temporary user in User Management. Change the synthetic name or ID and save. Reopen it and verify the same RFID association.', 'Correct saved changes; unchanged card association.', 'manual'],
            'TEMP-07' => ['Assign card to a registered account', 'Record the temporary card and registered test account. Use Assign to account. Scan again and inspect the resulting identity and moved history.', 'Assignment result; identity used on later scans; taps moved.', 'db'],
            'TEMP-08' => ['Review earlier unknown scans', 'Screenshot the original unknown scan. Add temporary details, then link the card to a registered account. Revisit the original row and compare.', 'Original outcomes and historical references preserved.', 'manual'],
            'TEMP-09' => ['Try an owned or blocked card', 'Prepare an owned card and a disabled card separately. Attempt temporary-user actions and later scans. Record rejected actions and whether restrictions remain.', 'Ownership conflict and security restrictions enforced.', 'both'],
        ]],
        'OWN' => ['RFID ownership and card replacement', 'SOP 1 and 6',
            'Prepare two test accounts and two unclaimed test RFID values. Record current ownership. Use User Management and the profile card / missing-ID settings. For simultaneous requests, use two separate sessions.',
            'Distinguish competing ownership, repeated physical taps, and repeated uploads of one event. They require different measurements.', [
            'OWN-01' => ['Assign one card to two accounts', 'Link an unclaimed card to account A. Try linking the same RFID to B. Record the conflict message and verify both accounts\' final ownership.', 'Rejected conflicts; final owner; unintended changes.', 'both'],
            'OWN-02' => ['Competing assignments at the same time', 'Open assignment forms for A and B in separate sessions. Submit the same unclaimed RFID as close together as possible. Inspect both responses and the single final owner.', 'Successful requests; rejected requests; final owner.', 'both'],
            'OWN-03' => ['Claim through different interfaces', 'List the registration, profile, staff-assignment and recovery routes. Try an owned test RFID through each. Check that each protects the existing owner.', 'Consistent enforcement through every assignment route.', 'manual'],
            'OWN-04' => ['Report a card missing', 'Report A\'s card missing and disable it. Reopen its status and scan it. Compare the disabled state and scan result with the expected behavior.', 'Disabled status; result of the next scan.', 'db'],
            'OWN-05' => ['Recover the previous card', 'Start with A\'s disabled missing card. Complete the recovery action. Recheck its state and perform a new scan.', 'Correct restoration and subsequent scan behavior.', 'db'],
            'OWN-06' => ['Replace a missing card', 'Record A\'s old card. Replace it with an unclaimed test card. Inspect ownership and scan both old and new cards.', 'New-card ownership; old-card disabled status.', 'db'],
            'OWN-07' => ['Replace using another owner\'s card', 'Give B a different card. Try to replace A\'s missing card with B\'s card. Record rejection and verify neither account\'s ownership changed.', 'Rejection; original ownership preserved for both accounts.', 'manual'],
        ]],
        'OFF' => ['Offline recording and synchronization', 'SOP 2',
            'While online, sign in and open the offline scanner once so its resources and card list are prepared. Record the server history baseline. Use browser Developer Tools › Network › Offline to interrupt the scanner connection.',
            'Keep an independent expected-event list. Record queue states before and after each interruption, together with event identifiers.', [
            'OFF-01' => ['Disconnect after preparing the scanner', 'Set the scanner browser to Offline. Enter a defined test scan. Check its waiting status and verify the server has not received it yet.', 'Events stored locally while disconnected.', 'manual'],
            'OFF-02' => ['Record several offline scans', 'Write a ledger of N events. Record them while offline. Compare the local queue with N.', 'Expected event count; queue count; completeness.', 'manual'],
            'OFF-03' => ['Refresh or reopen before reconnecting', 'Keep queued events unsynchronized. Refresh, then close and reopen the browser while still offline. Check whether the queue persists.', 'Queued records retained across browser restart.', 'manual'],
            'OFF-04' => ['Restore connectivity', 'Record queue size and reconnection time. Go Online (Sync now if needed). Record completion time and compare server rows with the ledger.', 'Synchronized count; completion time; remaining queue.', 'both'],
            'OFF-05' => ['Upload identical queued events again', 'Preserve a test upload and its event IDs using a request tool. Resubmit the identical payload. Count unique stored events and extra rows.', 'Extra records created for the same event identifiers.', 'db'],
            'OFF-06' => ['Disconnect during synchronization', 'Queue a batch offline. Reconnect and interrupt during upload. Reconnect again and compare retries, remaining queue and final unique records.', 'Retries; remaining queue; missing or duplicate records.', 'both'],
            'OFF-07' => ['Staff session expires before upload', 'Queue events, then sign the staff session out in another tab. Reconnect and observe. Sign in again and verify retained events synchronize.', 'Events retained; behavior after signing in again.', 'manual'],
            'OFF-08' => ['Synchronize earlier event timestamps', 'Record an offline event and its actual time. Wait a documented interval before reconnecting. Compare the stored scan time with the sync time.', 'Original scan time versus synchronization time.', 'db'],
            'OFF-09' => ['Ownership changes while scanner is offline', 'Prepare the scanner and disconnect it. Change test-card ownership from another session, then scan offline. Reconnect and compare the local display with the final records.', 'Cached recognition versus final server handling.', 'manual'],
            'OFF-10' => ['Invalid, old or future-dated events', 'In a request tool, prepare invalid, too-old and future-dated events. Submit them to synchronization. Compare response reasons and stored rows.', 'Accepted/rejected events; explanation; stored records.', 'manual'],
        ]],
        'PRES' => ['Campus presence', 'SOP 3 and 9',
            'Prepare test accounts and an independent inside/outside roster. Use a gate reader, the presence views, and an Android phone with Count me on campus on and the permissions allowed. Record timestamps and allow for the freshness and grace periods.',
            'These trials evaluate presence-estimation rules. A simulated count does not establish continuously accurate physical presence.', [
            'PRES-01' => ['Known gate entry/exit sequence', 'Write a known gate sequence for the roster. Submit each event in order. Compare the campus count and each account state after every step.', 'Expected versus displayed campus population.', 'both'],
            'PRES-02' => ['Entry with no recorded exit', 'Scan a test account in. Omit the exit with phone presence off. Observe the last-known state over defined intervals.', 'Resulting last-known status and count.', 'both'],
            'PRES-03' => ['Phone departure after missed exit scan', 'Enter with the card and turn on phone presence. Move the phone beyond the fence without a card exit. After the grace interval, inspect status and phone-marked history.', 'Status correction; phone-marked history.', 'both'],
            'PRES-04' => ['Phone arrival after missed entry scan', 'Establish a phone outside baseline. Move inside without a card entry. After reporting, inspect campus status and phone-generated history.', 'Status correction; resulting history.', 'both'],
            'PRES-05' => ['Recent card event conflicts with phone', 'Record a gate event and its time. Supply an opposite phone state within, then outside, the grace period. Compare resulting states and history.', 'Behavior under timing and conflict-handling rules.', 'manual'],
            'PRES-06' => ['Brief boundary-side changes', 'Record a stable starting side. Repeat a documented near-boundary route. Compare phone readings, status flips and history with the actual sequence.', 'Unexpected status flips; added or removed history.', 'both'],
            'PRES-07' => ['Phone stops reporting', 'Start with fresh phone presence. Disable its connection or location and record the stop time. Check status at planned intervals until freshness handling applies.', 'Freshness handling; status and count over time.', 'manual'],
            'PRES-08' => ['Turn linked phone presence off', 'Record the phone state. Turn Count me on campus off in Settings. Inspect the resulting state and removal of phone information.', 'Applicable phone-presence information removed.', 'manual'],
            'PRES-09' => ['Several users change status together', 'Plan several accounts\' transitions and the expected total. Send their events in a short interval. Compare final states and the total.', 'Correct individual states and aggregate count.', 'both'],
        ]],
        'OCC' => ['Building occupancy and privacy', 'SOP 4 and 7',
            'In Occupancy, configure two test buildings and map distinct door reader names to each. Keep a separate gate reader. Use explicit entry/exit directions and those reader names in the scanner. Start with a documented baseline.',
            'Use an independently observed headcount for physical accuracy. Synthetic events can establish counting-logic correctness only.', [
            'OCC-01' => ['Known group enters a building', 'Write the expected count for building B1. Record each test account entering through B1\'s door reader. Compare the displayed count with the roster.', 'Expected occupancy; displayed occupancy; difference.', 'both'],
            'OCC-02' => ['Building exit while still on campus', 'Start with a B1 occupant. Record a building-door exit without a gate exit. Compare B1, grounds and campus counts.', 'Building count; grounds count; campus total.', 'both'],
            'OCC-03' => ['Move between buildings', 'Record an occupant\'s B1 exit and B2 entry. Refresh Occupancy. Check the person is in B2 once and the campus total is unchanged.', 'Correct reassignment; no double counting.', 'manual'],
            'OCC-04' => ['Occupants leave campus', 'Start with known occupants. Record gate exits for selected accounts. Confirm the campus and building counts change.', 'Removal from campus and building totals.', 'both'],
            'OCC-05' => ['Configured capacity is exceeded', 'Set a test capacity for B1. Add enough occupants to exceed it. Inspect the over-capacity indicator.', 'Correct over-capacity count and display.', 'both'],
            'OCC-06' => ['Unassigned or misconfigured reader', 'Record the reader mapping. Use an unassigned reader, then a misassigned one. Inspect the effects and restore the mapping.', 'Event classification; resulting count error.', 'manual'],
            'OCC-07' => ['Phone building/area context goes stale', 'Establish phone building context. Stop phone reports and record the last report time. Check behavior over the freshness period.', 'Outdated context handling and count changes.', 'manual'],
            'OCC-08' => ['Compare with an observed headcount', 'At a chosen time, count actual test occupants. Capture the system count for the same area and time. Calculate signed and absolute differences.', 'Matched time; observed count; system count; signed and absolute error.', 'both'],
            'OCC-09' => ['Authorized versus unauthorized views', 'Open the same view as authorized safety staff and as a restricted account. Inspect visible details and attempted exports.', 'Information exposed; access permitted or rejected.', 'manual'],
            'OCC-10' => ['Review occupancy history', 'Run a known sequence while history recording is active. Inspect saved samples in Look back. Compare counts, timestamps and intervals with your ledger.', 'Saved timestamps; counts; actual sample intervals.', 'db'],
        ]],
        'EMG' => ['Emergency accountability and drill reports', 'SOP 5 and 11',
            'Use a test environment, authorized safety staff and a known synthetic roster. Configure buildings and save occupancy samples. Prepare a test-only alert audience (Alert › Custom). This is an information-handling exercise; screen counts do not prove safe evacuation.',
            'Grounds counts and building exits do not confirm safe assembly-point arrival. The system does not independently verify that outcome for each person.', [
            'EMG-01' => ['Emergency mode with a known roster', 'Establish a known on-campus roster. Start emergency mode as authorized staff. Compare the displayed population and emergency information with the roster.', 'Displayed population; available emergency information.', 'both'],
            'EMG-02' => ['Generate the protected roll call', 'Record the expected named roster. Unlock the roll call with authorized access and view it. Count correct, missing and extra accounts.', 'Correctly included, missing and incorrectly included accounts.', 'manual'],
            'EMG-03' => ['Synthetic assistance needs', 'Give selected synthetic profiles sample assistance needs. Inspect the emergency information as permitted and restricted roles. Record whether access matches permissions.', 'Correct availability to permitted safety staff.', 'manual'],
            'EMG-04' => ['Move occupants from buildings to grounds', 'Start with known building occupants. Submit planned building exits. Compare building and grounds counts at each recorded time.', 'Building counts; grounds counts; transition times.', 'both'],
            'EMG-05' => ['Leave selected users inside buildings', 'Define which accounts stay in buildings. Move only the others out. Compare the remaining estimates with the roster.', 'Remaining-person estimates versus expected roster.', 'manual'],
            'EMG-06' => ['Select a drill reporting window', 'Ensure occupancy samples exist around the exercise. Select that window in Drill report. Compare start/end counts and sample coverage with your ledger.', 'Starting/ending counts; available sample count.', 'db'],
            'EMG-07' => ['Enable faster occupancy recording', 'Start Record every 5 minutes in Drill report. Keep the recording active. Inspect saved sample timestamps and calculate actual intervals.', 'Actual recording intervals; missing samples.', 'db'],
            'EMG-08' => ['Send an announcement during the exercise', 'Choose only the test audience. Publish a clearly labeled test notice. Compare intended recipients, dispatch, receipt and seen/opened records.', 'Intended audience; dispatch; receipts; seen/opened records.', 'db'],
            'EMG-09' => ['Compare drill report with known events', 'Keep the planned event sequence and times. Generate the drill report for that period. Compare its trends with your ledger and note sampling limits.', 'Correct trend; discrepancies; sample-time limitations.', 'both'],
        ]],
        'MAP' => ['Maps, geofencing and routing', 'SOP 9 and 10',
            'In Map Manager, prepare a saved campus fence, connected walkways, at least two safe places, and test gate and danger-area settings. Open the user Campus Map. Keep an independent copy of the intended map.',
            'Built-in evacuation simulations produce model outputs. Their travel times are not measured human evacuation times; staff review of routes is separate evidence.', [
            'MAP-01' => ['Different mapped starting positions', 'Select documented starting points. Request a route from each. Record availability, chosen safe place and computation time.', 'Route availability; destination; computation time.', 'manual'],
            'MAP-02' => ['Several reachable safe places', 'Make at least two safe places reachable. Compare their walking lengths from one start. Request a route and compare the destination.', 'Selected destination; route length; expected route.', 'manual'],
            'MAP-03' => ['Close a configured gate', 'Record a route through a test gate. Close that gate. Request the same route and check it avoids the closure or reports no route.', 'Whether the route respects the closure.', 'manual'],
            'MAP-04' => ['Add a configured danger area', 'Record a baseline route. Save a danger area across a test path. Request the route again and inspect excluded paths.', 'Whether affected paths are excluded.', 'manual'],
            'MAP-05' => ['Disconnect every path to a safe place', 'Save restrictions that disconnect every safe place from one start. Request the route. Record the unavailable-route response.', 'Correct unavailable-route behavior.', 'manual'],
            'MAP-06' => ['Change walkway or safe-area configuration', 'Save a documented change in Map Manager. Refresh the user map. Compare the displayed map and route with the change.', 'User-map update and route change.', 'both'],
            'MAP-07' => ['Deny location permission', 'Deny location permission. Attempt the map task. Record the message, fallback and whether the task can be completed.', 'Fallback behavior; task completion.', 'manual'],
            'MAP-08' => ['Clearly inside/outside geofence points', 'Choose points clearly inside and outside the fence. Use the geofence test or a phone trial. Compare the classification with each point.', 'Known point classification versus system result.', 'manual'],
            'MAP-09' => ['Repeated near-boundary points', 'Mark repeatable points near the boundary. Repeat the trial and record readings. Count unexpected classifications and transitions.', 'False transitions; classification consistency.', 'both'],
            'MAP-10' => ['Poor GPS or indoor conditions', 'Record indoor/poor-GPS conditions and reported accuracy. Observe location and geofence behavior for a defined period. Record missing readings and wrong classifications.', 'Reading availability; uncertainty; misclassifications.', 'manual'],
            'MAP-11' => ['Compare against an independent map', 'Prepare an independently checked walkway map. Generate routes for selected starts and restrictions. Compare connectivity, segments and lengths.', 'Path connectivity; route length; restrictions respected.', 'manual'],
        ]],
        'NOT' => ['Announcements and notifications', 'SOP 6 and 11',
            'Use a test-only audience and an Android phone signed into a synthetic account. Record app version, network, notification permission and push readiness. Open Campus Alerts and user Notifications. Use a second test account to check targeting.',
            'Separate send attempts, provider acceptance, device receipt, display, seen and opened events. Do not count a send request as confirmed delivery.', [
            'NOT-01' => ['Send an ordinary announcement', 'Sign in two test recipients. Send a labeled announcement to the test audience. Inspect their notification lists and the delivery information.', 'Intended recipients; resulting in-app notices.', 'db'],
            'NOT-02' => ['Target supported audience groups', 'List expected included and excluded accounts per audience. Send a labeled notice. Count incorrect inclusions and exclusions.', 'Correct recipients; incorrect inclusions/exclusions.', 'both'],
            'NOT-03' => ['Send an emergency notice', 'Record recipient preferences and audience. Send a labeled emergency notice. Compare dispatch and preference/override behavior.', 'Dispatch behavior; applicable preference handling.', 'db'],
            'NOT-04' => ['Push while Android app is open', 'Keep the app open with push allowed. Send a timed notice. Record device receipt, display and delay separately.', 'Device receipt; display; delay.', 'both'],
            'NOT-05' => ['Push while app is in the background', 'Put the app in the background. Send a timed notice. Record device and network state, receipt, display and delay.', 'Device receipt; display; delay.', 'both'],
            'NOT-06' => ['Push under closed-app conditions', 'Define the closed-app condition (swipe-away versus force-stop). Test each with a timed notice. Record receipt and display.', 'Actual device state; receipt; display; delay.', 'manual'],
            'NOT-07' => ['Phone offline then reconnected', 'Disconnect the phone and record the time. Send a notice, then reconnect after a documented delay. Record whether and when it arrives.', 'Whether and when the notice arrives.', 'manual'],
            'NOT-08' => ['Notification permission denied', 'Deny notification permission. Send a notice. Compare the phone display with the notice in the in-app list.', 'In-app availability versus phone display.', 'manual'],
            'NOT-09' => ['Invalid or outdated push token', 'Use a known invalid token through a test tool. Trigger a test send. Inspect the reported error and token handling.', 'Reported failure; token/failure handling.', 'both'],
            'NOT-10' => ['View and open a notice', 'Receive a notice without opening it. View the list, then open it. Compare recorded received, seen and opened stages.', 'Distinct received, seen and opened records.', 'db'],
            'NOT-11' => ['Sign out before another announcement', 'Record the phone\'s account and token. Sign out and send another test notice. Check whether the former account still receives it.', 'Correct device/account notification association.', 'manual'],
        ]],
        'AUTH' => ['Accounts, staff access and permissions', 'SOP 1 and 8; supporting security',
            'Use separate test accounts for an ordinary user, authorized staff and unrelated identities. Record permissions and identifiers before each run. Use a test environment; do not alter real people\'s records or credentials.',
            'Use synthetic accounts in a dedicated test environment. Existing duplicate-email records are a separate case from public registration rejecting a used email.', [
            'AUTH-01' => ['Register with an existing email', 'Record an email already used by a test account. Attempt public registration with it and different details. Record rejection and verify records are unchanged.', 'Correct rejection and account records preserved.', 'manual'],
            'AUTH-02' => ['Edit a student ID number', 'Sign in as a test student and open Profile. Edit the student ID to a valid unused value, then an invalid or taken one. Inspect validation and saved data.', 'Validation; saved value; account consistency.', 'manual'],
            'AUTH-03' => ['Leave an employee ID blank', 'Sign in as a test employee. Clear the optional employee ID and save. Reopen the profile.', 'Correct optional-ID handling.', 'manual'],
            'AUTH-04' => ['Staff credentials in the user portal', 'Use a staff username and password on the normal sign-in. Follow the linked-profile flow. Verify the personal employee identity and access.', 'Correct linked personal account and permitted access.', 'both'],
            'AUTH-05' => ['Unrelated accounts share an email', 'Use test accounts that share an email but are not linked. Sign in separately. Check neither gains the other\'s identity or staff badge.', 'Separate identities; no incorrect staff badge/link.', 'both'],
            'AUTH-06' => ['Inspect staff profile tags', 'Sign in to linked ADMIN, DRRM and SECURITY test profiles. Open their profiles. Compare staff tags with the staff link.', 'Correct ADMIN, DRRM or SECURITY association.', 'both'],
            'AUTH-07' => ['Ordinary user attempts staff action', 'Sign in as an ordinary user. Request a staff-only page or action. Record server rejection and verify no data change.', 'Server-side rejection; no unintended change.', 'manual'],
            'AUTH-08' => ['Change a record identifier in a request', 'Capture an authorized request for your test record. In a request tool, change its target ID to another synthetic account. Check rejection.', 'Access to another person\'s record prevented.', 'manual'],
            'AUTH-09' => ['Invalid form token or expired session', 'Record a valid form request. Submit copies with an invalid form token and an expired session. Inspect rejection.', 'Rejection; no unintended data change.', 'manual'],
            'AUTH-10' => ['Staff action outside role permissions', 'Choose an action outside a staff role\'s permissions. Attempt it through the page and a direct request. Check rejection and the audit entry.', 'Access boundary; rejection; applicable audit record.', 'both'],
        ]],
        'ANA' => ['Analytics and reporting', 'SOP 7',
            'Prepare a small independent event ledger with known card results, directions, dates and reader names. Record the events through normal workflows. Open Analytics, Occupancy and the exports for the same window.',
            'Compare outputs with an independent dataset or calculation, rather than another screen using the same calculation.', [
            'ANA-01' => ['Known entry/exit dataset', 'Write expected entry/exit totals for a small ledger. Record the events. Select the matching report window and compare totals.', 'Expected versus reported totals and trends.', 'db'],
            'ANA-02' => ['Dataset includes unknown and flagged scans', 'Include recognized, unknown and flagged events. Generate the result breakdown. Compare each category with the ledger.', 'Correct result-category breakdown.', 'db'],
            'ANA-03' => ['Events at known dates and hours', 'Create events at known times. Open the matching heat map. Compare each expected date/hour cell.', 'Correct time-based heat-map cells.', 'db'],
            'ANA-04' => ['Phone history mixed with card scans', 'Create card events and phone-generated history. Open gate-traffic analytics and presence views. Check phone records are not counted as card traffic.', 'Correct separation of phone presence and gate traffic.', 'db'],
            'ANA-05' => ['Apply date and reader filters', 'Prepare records inside/outside the dates and at different readers. Apply the filters. Compare included and excluded events with the ledger.', 'Correct included and excluded records.', 'db'],
            'ANA-06' => ['Compare charts with stored records', 'Calculate selected totals from saved records or an export. Open the chart. Record agreement or the exact discrepancy.', 'Numerical agreement and discrepancies.', 'db'],
            'ANA-07' => ['Compare exports and display', 'Set one window and filter combination. Download an export. Compare its rows, totals and formatting with the display.', 'Completeness; matching values; format consistency.', 'manual'],
            'ANA-08' => ['Generate a report without records', 'Select a window without records. Open the report and export. Check the empty state.', 'Correct empty state; no misleading values.', 'manual'],
            'ANA-09' => ['Delayed offline uploads', 'Create offline events at earlier times. Upload them later. Compare reports by event time with sync details and your ledger.', 'Correct event-time versus synchronization-time reporting.', 'db'],
        ]],
        'PERF' => ['Performance and participant tasks', 'Cross-cutting evaluation',
            'Define workload levels and repetitions before testing. Use a local or staging server and a request tool or browser timing tools. For usability, obtain consent, define the task and success condition, and record participant roles separately from synthetic accounts.',
            'Developer runs are functional tests. Count actual people and roles separately for usability; several accounts used by one person are not several respondents.', [
            'PERF-01' => ['Increase simultaneous test requests', 'Choose request levels in a load tool. Run the same workflow at each level. Save request counts, response times and failures.', 'Request count; median/slow response time; successes/failures.', 'manual'],
            'PERF-02' => ['Increase stored record volume', 'Prepare small, medium and larger synthetic record sets. Load the same dashboard repeatedly. Save loading times and dataset sizes.', 'Record count; dashboard/report loading time.', 'both'],
            'PERF-03' => ['Synchronize a larger offline backlog', 'Prepare a documented offline backlog. Reconnect and time clearance. Compare queue size, unique records and throughput.', 'Queue size; throughput; clearance time; extra/missing records.', 'both'],
            'PERF-04' => ['Observe failures under increasing load', 'Increase the workload gradually. Capture server logs and client outcomes. Record failures and duplicates by workload.', 'Database errors; failed requests; duplicate records.', 'manual'],
            'PERF-05' => ['Compare defined workload levels', 'Fix device and network conditions and timing definitions. Repeat the workload levels. Compare counts and timing summaries.', 'Users/requests/records; conditions; timing measures.', 'both'],
            'PERF-06' => ['Participant registers or edits a profile', 'Give a consenting participant a registration or profile task. Observe without coaching. Record success, time, errors, help and comments.', 'Completion; time; errors; assistance; comments.', 'manual'],
            'PERF-07' => ['Participant finds personal history', 'Ask the participant to find a record in their own history. Observe. Record completion, time, errors, help and feedback.', 'Completion; time; errors; assistance; comments.', 'manual'],
            'PERF-08' => ['Authorized participant adds a temporary user', 'Give an authorized participant an unassigned test card and synthetic details. Ask them to use Add temporary user. Record outcomes and feedback.', 'Completion; time; errors; assistance; comments.', 'manual'],
            'PERF-09' => ['Participant locates a safe area', 'Give the participant a safety-map task and starting point. Ask them to find a designated safe place. Record completion, time, errors and comments.', 'Completion; time; errors; assistance; comments.', 'manual'],
            'PERF-10' => ['Authorized participant publishes a test notice', 'Give an authorized participant a test-only audience and notice task. Observe publication. Record completion, time, mistakes and feedback.', 'Completion; time; errors; assistance; comments.', 'manual'],
        ]],
    ];
}

/** Every saved manual record: [item => data]. */
function test_checklist_load(mysqli $conn): array
{
    $items = [];
    foreach ($conn->query('SELECT item, data_json, updated_at FROM test_checklist')->fetch_all(MYSQLI_ASSOC) as $row) {
        $items[$row['item']] = (json_decode((string) $row['data_json'], true) ?: []) + ['_at' => $row['updated_at']];
    }
    return $items;
}

/** Whether $item names something the checklist keeps: a scenario, 'meta', or a section's notes. */
function test_checklist_item_ok(string $item): bool
{
    if ($item === 'meta') return true;
    foreach (test_checklist_sections() as $key => $section) {
        if ($item === "notes:{$key}" || isset($section[4][$item])) return true;
    }
    return false;
}

/** Cleans one manual record (text lengths, known result values) and saves it. Returns the cleaned data, or null. */
function test_checklist_save(mysqli $conn, string $item, array $data, int $adminId): ?array
{
    if (!test_checklist_item_ok($item)) return null;
    $text = static fn(string $key, int $max) => mb_substr(trim((string) ($data[$key] ?? '')), 0, $max);
    if ($item === 'meta') {
        $clean = [];
        foreach (['researcher', 'build', 'dates', 'environment', 'devices'] as $key) $clean[$key] = $text($key, 300);
        $clean['evidence'] = array_values(array_intersect((array) ($data['evidence'] ?? []), ['software', 'physical', 'participants']));
    } elseif (str_starts_with($item, 'notes:')) {
        $clean = ['notes' => $text('notes', 6000), 'run' => $text('run', 120), 'tester' => $text('tester', 120)];
    } else {
        $result = (string) ($data['result'] ?? '');
        $date = (string) ($data['date'] ?? '');
        $clean = ['done' => !empty($data['done']), 'result' => isset(TEST_CHECKLIST_RESULTS[$result]) ? $result : '', 'actual' => $text('actual', 4000), 'evidence' => $text('evidence', 200),
            'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4)) ? $date : ''];
    }
    $before = test_checklist_load($conn)[$item] ?? [];
    $json = json_encode($clean, JSON_UNESCAPED_UNICODE);
    $stmt = $conn->prepare('INSERT INTO test_checklist (item, data_json, updated_by_admin_id) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE data_json = VALUES(data_json), updated_by_admin_id = VALUES(updated_by_admin_id)');
    $stmt->bind_param('ssi', $item, $json, $adminId);
    $stmt->execute();
    // The audit log keeps the decisions (done, result), not every keystroke of the notes.
    if (isset($clean['result']) && (($before['result'] ?? '') !== $clean['result'] || !empty($before['done']) !== $clean['done'])) {
        admin_audit_log($conn, 'test_checklist_saved', 'test_checklist', null, ['scenario' => $item, 'done' => $clean['done'], 'result' => $clean['result'] ?: 'none']);
    }
    return $clean;
}

/** The value at fraction $p (0..1) of a list of numbers, or null. */
function test_checklist_percentile(array $values, float $p): ?float
{
    if (!$values) return null;
    sort($values);
    return (float) $values[(int) min(count($values) - 1, floor($p * (count($values) - 1) + 0.5))];
}

/**
 * Measurements from the database for [$from, $to] (Y-m-d, inclusive): [section key => ['metrics' => [[label, value,
 * scenario ids, tone: 'good' | 'warn' | 'bad' | none]], 'finding' => paragraph]], plus 'overall' => paragraph. Counts and timings only, never names.
 */
function test_checklist_measure(mysqli $conn, string $from, string $to): array
{
    $start = $from . ' 00:00:00';
    $end = date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00';
    $one = static function (string $sql, array $params = []) use ($conn) {
        $stmt = $conn->prepare($sql);
        if ($params) $stmt->bind_param(str_repeat('s', count($params)), ...$params);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_row();
        return $row ? $row[0] : null;
    };
    $all = static function (string $sql, array $params = []) use ($conn): array {
        $stmt = $conn->prepare($sql);
        if ($params) $stmt->bind_param(str_repeat('s', count($params)), ...$params);
        $stmt->execute();
        return $stmt->get_result()->fetch_all(MYSQLI_NUM);
    };
    $range = [$start, $end];
    $n = static fn($v) => number_format((int) $v);
    $ms = static fn(?float $v) => $v === null ? '—' : number_format($v, $v < 10 ? 1 : 0) . ' ms';
    $pct = static fn(int $part, int $whole) => $whole ? round($part * 100 / $whole, 1) . '%' : '—';
    $period = date('M j, Y', strtotime($from)) . ($from === $to ? '' : ' to ' . date('M j, Y', strtotime($to)));
    $card = "source = 'card' AND scanned_at >= ? AND scanned_at < ?";
    $out = [];

    // ---------- RFID ----------
    $entries = (int) $one("SELECT COUNT(*) FROM rfid_scans WHERE {$card} AND result = 'recognized' AND direction = 'entry'", $range);
    $exits = (int) $one("SELECT COUNT(*) FROM rfid_scans WHERE {$card} AND result = 'recognized' AND direction = 'exit'", $range);
    $unknown = (int) $one("SELECT COUNT(*) FROM rfid_scans WHERE {$card} AND result = 'unrecognized'", $range);
    $unknownCards = (int) $one("SELECT COUNT(DISTINCT rfid_number) FROM rfid_scans WHERE {$card} AND result = 'unrecognized'", $range);
    $flagged = (int) $one("SELECT COUNT(*) FROM rfid_scans WHERE {$card} AND result = 'flagged'", $range);
    $taps = $entries + $exits + $unknown + $flagged;
    $live = array_map(static fn($r) => (float) $r[0], $all("SELECT processing_duration_ms FROM rfid_scans WHERE {$card} AND processing_duration_ms IS NOT NULL LIMIT 20000", $range));
    $bannedRecognized = (int) $one("SELECT COUNT(*) FROM rfid_scans s JOIN users u ON u.id = s.user_id WHERE s.source = 'card' AND s.scanned_at >= ? AND s.scanned_at < ? AND s.result = 'recognized' AND u.is_banned = 1", $range);
    // Repeat taps: the same card again within 2 minutes; and within the 5-second cooldown (should not be stored).
    $repeat2 = 0; $repeat5 = 0; $prev = [];
    foreach ($all("SELECT rfid_number, UNIX_TIMESTAMP(scanned_at) FROM rfid_scans WHERE {$card} ORDER BY rfid_number, scanned_at LIMIT 50000", $range) as [$rfid, $at]) {
        if (isset($prev[$rfid])) { $gap = (int) $at - $prev[$rfid]; if ($gap <= 120) $repeat2++; if ($gap < SCAN_REPEAT_COOLDOWN_SECONDS) $repeat5++; }
        $prev = [$rfid => (int) $at];
    }
    // Direction consistency: two entries (or two exits) in a row for the same person.
    $breaks = 0; $last = [null, null]; $people = 0;
    foreach ($all("SELECT COALESCE(CONCAT('u', user_id), CONCAT('t', temporary_profile_id)), direction FROM rfid_scans WHERE {$card} AND result = 'recognized' AND direction IN ('entry', 'exit') ORDER BY 1, scanned_at, id LIMIT 50000", $range) as [$who, $dir]) {
        if ($last[0] === $who && $last[1] === $dir) $breaks++;
        if ($last[0] !== $who) $people++;
        $last = [$who, $dir];
    }
    $readers = (int) $one("SELECT COUNT(DISTINCT reader_location) FROM rfid_scans WHERE {$card}", $range);
    $recognizedPeople = $people;
    $out['RFID'] = ['metrics' => [
        ['Gate card taps stored', $n($taps), ['RFID-01', 'RFID-02', 'RFID-03', 'RFID-04']],
        ['Recognized entries · exits', $n($entries) . ' · ' . $n($exits), ['RFID-01', 'RFID-02']],
        ['People / temporary users with recognized taps', $n($recognizedPeople), ['RFID-07']],
        ['Unrecognized taps (distinct unknown cards)', $n($unknown) . ' (' . $n($unknownCards) . ')', ['RFID-03']],
        ['Flagged taps (missing or blocked cards)', $n($flagged), ['RFID-04']],
        ['Live save time: median · 95th percentile (n)', $ms(test_checklist_percentile($live, .5)) . ' · ' . $ms(test_checklist_percentile($live, .95)) . ' (' . $n(count($live)) . ')', ['RFID-01']],
        ['Recognized taps from currently banned accounts', $n($bannedRecognized), ['RFID-05'], $bannedRecognized ? 'warn' : 'good'],
        ['Same card again within 2 minutes', $n($repeat2), ['RFID-06']],
        ['Same card again within the ' . SCAN_REPEAT_COOLDOWN_SECONDS . '-second cooldown (stored)', $n($repeat5), ['RFID-06'], $repeat5 ? 'warn' : 'good'],
        ['Same direction twice in a row (entry-entry or exit-exit)', $n($breaks), ['RFID-07'], $breaks ? 'warn' : 'good'],
        ['Reader locations used', $n($readers), ['RFID-09']],
    ]];
    $out['RFID']['finding'] = $taps === 0
        ? "No gate card taps were stored from {$period}, so RFID verification cannot be evaluated from the database for this period. Run the RFID scenarios first, then measure again."
        : "From {$period}, the system stored {$n($taps)} gate card taps: {$n($entries)} recognized entries, {$n($exits)} recognized exits, {$n($unknown)} unrecognized taps from {$n($unknownCards)} unknown card(s), and {$n($flagged)} flagged taps from missing or blocked cards. "
            . "Recognized cards made up {$pct($entries + $exits, $taps)} of all taps. "
            . (count($live) ? "Live taps were saved in a median of {$ms(test_checklist_percentile($live, .5))} (95th percentile {$ms(test_checklist_percentile($live, .95))}, {$n(count($live))} timed taps), which is the server's processing time, not the time a person waits at the gate. " : '')
            . ($repeat5 === 0 ? "No tap of the same card was stored within the {$n(SCAN_REPEAT_COOLDOWN_SECONDS)}-second repeat cooldown, showing that accidental double taps were not recorded twice. " : "{$n($repeat5)} tap(s) of the same card were stored within the {$n(SCAN_REPEAT_COOLDOWN_SECONDS)}-second cooldown; these come from before the current cooldown was set or from manual corrections and should be reviewed. ")
            . ($bannedRecognized === 0 ? 'No currently banned account had a recognized tap in the period. ' : "{$n($bannedRecognized)} recognized tap(s) belong to accounts that are banned now; check whether they were made before the ban. ")
            . ($breaks === 0 ? 'Every person\'s recognized taps alternated correctly between entry and exit.' : "{$n($breaks)} time(s) a person had the same direction twice in a row, usually from manual Entry/Exit mode or a missed tap; these are expected in manual-mode tests and should be explained in the test record.")
            . ' Physical reader detection (cards presented versus reads) is not stored and must be counted by hand (RFID-10).';

    // ---------- TEMP ----------
    $tempNow = (int) $one('SELECT COUNT(*) FROM temporary_rfid_profiles t WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.rfid_number = t.rfid_number AND u.deleted_at IS NULL)');
    $tempPhoto = (int) $one('SELECT COUNT(*) FROM temporary_rfid_profiles WHERE profile_picture IS NOT NULL');
    $tempSaved = (int) $one("SELECT COUNT(*) FROM admin_audit_logs WHERE action = 'temporary_rfid_saved' AND created_at >= ? AND created_at < ?", $range);
    $tempTaps = (int) $one("SELECT COUNT(*) FROM rfid_scans WHERE {$card} AND temporary_profile_id IS NOT NULL AND result = 'recognized'", $range);
    $moved = $all("SELECT details FROM admin_audit_logs WHERE action = 'temporary_rfid_transferred' AND created_at >= ? AND created_at < ?", $range);
    $movedTaps = array_sum(array_map(static fn($r) => (int) (json_decode((string) $r[0], true)['taps_moved'] ?? 0), $moved));
    $out['TEMP'] = ['metrics' => [
        ['Temporary users now (not yet assigned)', $n($tempNow), ['TEMP-01', 'TEMP-02']],
        ['… with a picture', $n($tempPhoto), ['TEMP-03']],
        ['Temporary details saved (added or edited) in the period', $n($tempSaved), ['TEMP-01', 'TEMP-02', 'TEMP-06']],
        ['Recognized taps by temporary users', $n($tempTaps), ['TEMP-05']],
        ['Temporary users assigned to a registered account', $n(count($moved)), ['TEMP-07']],
        ['Taps moved to the registered owner on assignment', $n($movedTaps), ['TEMP-07', 'TEMP-08']],
    ]];
    $out['TEMP']['finding'] = ($tempSaved + $tempTaps + count($moved)) === 0
        ? "No temporary-user activity was recorded from {$period}. Run the TEMP scenarios, then measure again."
        : "From {$period}, temporary RFID details were saved {$n($tempSaved)} time(s), and temporary users made {$n($tempTaps)} recognized gate tap(s), showing that a card without an account can be identified at the gate. "
            . (count($moved) ? "{$n(count($moved))} temporary user(s) were later assigned to a registered account, and {$n($movedTaps)} of their tap(s) moved to the owner's history, so no entry or exit was lost when the person registered. " : 'No temporary user was assigned to a registered account in this period, so the history transfer (TEMP-07) still needs a test run. ')
            . "There are {$n($tempNow)} unassigned temporary user(s) now, {$n($tempPhoto)} with a picture. Photo validation and editing (TEMP-04, TEMP-06) are checked by hand.";

    // ---------- OWN ----------
    $dupCards = (int) $one("SELECT COUNT(*) FROM (SELECT rfid_number FROM users WHERE COALESCE(rfid_number, '') <> '' AND deleted_at IS NULL GROUP BY rfid_number HAVING COUNT(*) > 1) x");
    $withCard = (int) $one("SELECT COUNT(*) FROM users WHERE COALESCE(rfid_number, '') <> '' AND deleted_at IS NULL");
    $accounts = (int) $one('SELECT COUNT(*) FROM users WHERE deleted_at IS NULL');
    $assigned = (int) $one("SELECT COUNT(*) FROM admin_audit_logs WHERE action = 'rfid_card_assigned' AND created_at >= ? AND created_at < ?", $range);
    $lost = (int) $one("SELECT COUNT(*) FROM security_reports WHERE report_type = 'lost_id' AND created_at >= ? AND created_at < ?", $range);
    $disabledNow = (int) $one("SELECT COUNT(*) FROM security_reports WHERE report_type = 'lost_id' AND card_disabled = 1");
    $recovered = (int) $one("SELECT COUNT(*) FROM security_reports WHERE report_type = 'lost_id' AND recovered_at >= ? AND recovered_at < ?", $range);
    $replaced = (int) $one("SELECT COUNT(*) FROM security_reports WHERE report_type = 'lost_id' AND COALESCE(replacement_rfid_number, '') <> '' AND recovered_at >= ? AND recovered_at < ?", $range);
    $out['OWN'] = ['metrics' => [
        ['Cards linked to more than one account (should be 0)', $n($dupCards), ['OWN-01', 'OWN-02'], $dupCards ? 'bad' : 'good'],
        ['Accounts with a card linked', $n($withCard) . ' of ' . $n($accounts), ['OWN-01']],
        ['Cards assigned by staff in the period', $n($assigned), ['OWN-01']],
        ['Missing-ID reports in the period', $n($lost), ['OWN-04']],
        ['Cards disabled now', $n($disabledNow), ['OWN-04']],
        ['Missing cards recovered · replaced in the period', $n($recovered) . ' · ' . $n($replaced), ['OWN-05', 'OWN-06']],
    ]];
    $out['OWN']['finding'] = "The database currently holds {$n($dupCards)} RFID number(s) linked to more than one account" . ($dupCards === 0 ? ', so card ownership is unique across all ' . $n($withCard) . ' linked cards; the database\'s unique constraint also refuses a second owner even when two requests arrive at the same moment (OWN-02). ' : '; these conflicts must be resolved and explained. ')
        . "From {$period}, staff assigned {$n($assigned)} card(s), {$n($lost)} card(s) were reported missing, and {$n($recovered)} missing-ID report(s) were closed by recovery or replacement ({$n($replaced)} with a replacement card). {$n($disabledNow)} card(s) are disabled now. "
        . 'Whether every route (sign-up, Profile, staff assignment, recovery) shows the conflict message is checked by hand (OWN-03, OWN-07).';

    // ---------- OFF ----------
    $synced = $all("SELECT TIMESTAMPDIFF(SECOND, scanned_at, synced_at), device_save_ms, sync_server_ms FROM rfid_scans WHERE {$card} AND synced_at IS NOT NULL LIMIT 20000", $range);
    $delays = array_map(static fn($r) => (float) $r[0], $synced);
    $deviceMs = array_filter(array_map(static fn($r) => $r[1] === null ? null : (float) $r[1], $synced), static fn($v) => $v !== null);
    $dupUuid = (int) $one("SELECT COUNT(client_uuid) - COUNT(DISTINCT client_uuid) FROM rfid_scans WHERE {$card} AND client_uuid IS NOT NULL", $range);
    $liveCount = (int) $one("SELECT COUNT(*) FROM rfid_scans WHERE {$card} AND synced_at IS NULL", $range);
    $duration = static fn(?float $s) => $s === null ? '—' : ($s < 120 ? round($s) . ' s' : ($s < 7200 ? round($s / 60) . ' min' : round($s / 3600, 1) . ' h'));
    $out['OFF'] = ['metrics' => [
        ['Taps saved offline and synced later', $n(count($synced)), ['OFF-04']],
        ['Taps saved live', $n($liveCount), ['OFF-04']],
        ['Extra rows for the same tap ID (should be 0)', $n($dupUuid), ['OFF-05', 'OFF-06'], $dupUuid ? 'bad' : 'good'],
        ['Time between tap and sync: median · longest', $duration(test_checklist_percentile($delays, .5)) . ' · ' . $duration($delays ? max($delays) : null), ['OFF-08']],
        ['Saving on the device: median', $ms(test_checklist_percentile(array_values($deviceMs), .5)), ['OFF-02']],
    ]];
    $out['OFF']['finding'] = !count($synced)
        ? "No offline tap was synced from {$period}, so offline recording cannot be evaluated from the database for this period. Run the OFF scenarios with the browser set offline, then measure again."
        : "From {$period}, {$n(count($synced))} tap(s) were recorded while the scanner was offline and synced later, alongside {$n($liveCount)} live tap(s). "
            . ($dupUuid === 0 ? 'Every synced tap was stored once: no tap ID appears twice, so re-sending the same queue did not create duplicates. ' : "{$n($dupUuid)} extra row(s) share a tap ID and should be investigated. ")
            . "Each synced tap kept its original tap time; the median gap between the tap and its arrival on the server was {$duration(test_checklist_percentile($delays, .5))} (longest {$duration($delays ? max($delays) : null)}), so reports place the tap at the moment it happened, not when it synced. "
            . 'Queue persistence across refreshes and expired sessions (OFF-01 to OFF-03, OFF-07) happens in the browser and is checked by hand.';

    // ---------- PRES ----------
    $phoneRows = (int) $one("SELECT COUNT(*) FROM rfid_scans WHERE source = 'phone' AND scanned_at >= ? AND scanned_at < ?", $range);
    $geoStretches = (int) $one('SELECT COUNT(*) FROM user_geo_events WHERE started_at < ? AND last_seen_at >= ?', [$end, $start]);
    $geoUsers = (int) $one('SELECT COUNT(DISTINCT user_id) FROM user_geo_events WHERE started_at < ? AND last_seen_at >= ?', [$end, $start]);
    require_once __DIR__ . '/campus_alerts.php';
    $onNow = (int) $one('SELECT COUNT(*) FROM users u WHERE u.deleted_at IS NULL AND ' . alert_on_campus_sql());
    $flips = $all("SELECT user_id, COUNT(*) FROM rfid_scans WHERE source = 'phone' AND scanned_at >= ? AND scanned_at < ? GROUP BY user_id, DATE(scanned_at) HAVING COUNT(*) > 4", $range);
    $out['PRES'] = ['metrics' => [
        ['Phone entry/exit rows (phone-marked history)', $n($phoneRows), ['PRES-03', 'PRES-04']],
        ['Phone inside/outside stretches · people', $n($geoStretches) . ' · ' . $n($geoUsers), ['PRES-03', 'PRES-04', 'PRES-06']],
        ['Person-days with more than 4 phone changes', $n(count($flips)), ['PRES-06'], $flips ? 'warn' : 'good'],
        ['On campus now (card or fresh phone)', $n($onNow), ['PRES-01', 'PRES-02', 'PRES-09']],
        ['Recognized gate entries · exits', $n($entries) . ' · ' . $n($exits), ['PRES-01', 'PRES-09']],
    ]];
    $out['PRES']['finding'] = "From {$period}, the gate recorded {$n($entries)} recognized entries and {$n($exits)} exits, and phones with Count me on campus added {$n($phoneRows)} phone-marked entry/exit row(s) from {$n($geoUsers)} person(s), correcting status when a gate tap was missed. "
        . (count($flips) === 0 ? 'No person had more than four phone status changes in one day, which suggests the 20 m buffer zone kept GPS drift near the fence from flipping status repeatedly. ' : "{$n(count($flips))} person-day(s) had more than four phone status changes and should be reviewed for drift near the fence. ")
        . "{$n($onNow)} people are counted on campus right now. These numbers show how the presence rules behaved on stored data; they do not prove that the count matched the people physically present, which needs an observed headcount.";

    // ---------- OCC ----------
    $samples = array_map(static fn($r) => [(int) $r[0], (int) $r[1], (int) $r[2]], $all('SELECT UNIX_TIMESTAMP(slot_at), total, is_emergency FROM occupancy_history WHERE slot_at >= ? AND slot_at < ? ORDER BY slot_at', $range));
    $gaps = []; $byDay = [];
    foreach ($samples as $i => [$at]) { if ($i) { $g = ($at - $samples[$i - 1][0]) / 60; if ($g <= 60) $gaps[] = $g; } $byDay[date('Y-m-d', $at)] = true; }
    $peak = $samples ? array_reduce($samples, static fn($best, $s) => !$best || $s[1] > $best[1] ? $s : $best) : null;
    $emergencySamples = count(array_filter($samples, static fn($s) => $s[2] === 1));
    $buildingsSet = (int) $one('SELECT COUNT(*) FROM campus_buildings');
    $withReaders = (int) $one("SELECT COUNT(*) FROM campus_buildings WHERE readers_json IS NOT NULL AND readers_json NOT IN ('', '[]', 'null')");
    $out['OCC'] = ['metrics' => [
        ['Buildings set up · with door readers', $n($buildingsSet) . ' · ' . $n($withReaders), ['OCC-01', 'OCC-06']],
        ['Saved occupancy samples · days covered', $n(count($samples)) . ' · ' . $n(count($byDay)), ['OCC-10']],
        ['Time between samples: median · most (same hour)', ($gaps ? round(test_checklist_percentile($gaps, .5)) . ' min · ' . round(max($gaps)) . ' min' : '—'), ['OCC-10']],
        ['Busiest saved moment', $peak ? $n($peak[1]) . ' on campus, ' . date('M j g:i A', $peak[0]) : '—', ['OCC-01', 'OCC-05']],
        ['Samples saved during an emergency', $n($emergencySamples), ['OCC-10']],
    ]];
    $out['OCC']['finding'] = !count($samples)
        ? "No occupancy samples were saved from {$period}, so occupancy history cannot be evaluated for this period."
        : "From {$period}, the system saved {$n(count($samples))} occupancy samples over {$n(count($byDay))} day(s), with a median of " . round(test_checklist_percentile($gaps, .5) ?? 0) . " minutes between samples (the target is 15 minutes, 5 during an emergency or a drill). "
            . "The busiest saved moment had {$n($peak[1])} people on campus at " . date('g:i A, M j', $peak[0]) . '. '
            . "{$n($buildingsSet)} building(s) are set up, {$n($withReaders)} with door readers; " . ($buildingsSet ? 'building counts come from door taps and phones. ' : 'with no buildings set up, only campus and grounds totals can be compared. ')
            . 'Physical accuracy requires comparing these counts with an observed headcount at the same time (OCC-08); synthetic events only show that the counting logic works.';

    // ---------- EMG ----------
    $started = (int) $one("SELECT COUNT(*) FROM admin_audit_logs WHERE action = 'campus_emergency_started' AND created_at >= ? AND created_at < ?", $range);
    $alerts = $all("SELECT COUNT(*), SUM(seen_at IS NOT NULL), SUM(opened_at IS NOT NULL) FROM user_notifications WHERE title LIKE 'Emergency mode is on%' AND created_at >= ? AND created_at < ?", $range)[0];
    $fast = $gaps ? count(array_filter($gaps, static fn($g) => $g <= 6)) : 0;
    $out['EMG'] = ['metrics' => [
        ['Emergencies started (drills included)', $n($started), ['EMG-01']],
        ['Emergency alerts delivered in the app · seen · opened', $n($alerts[0]) . ' · ' . $n($alerts[1]) . ' · ' . $n($alerts[2]), ['EMG-08']],
        ['Samples saved during an emergency', $n($emergencySamples), ['EMG-06', 'EMG-07']],
        ['Sample gaps of 5 minutes (fast recording)', $n($fast), ['EMG-07']],
    ]];
    $out['EMG']['finding'] = $started === 0 && $emergencySamples === 0
        ? "No emergency or drill was started from {$period}. Run an EMG drill (Map Manager › Emergency, Drill report › Record every 5 minutes), then measure again."
        : "From {$period}, emergency mode was started {$n($started)} time(s). The in-app emergency alert reached {$n($alerts[0])} account(s); {$n($alerts[1])} saw it in their notification list and {$n($alerts[2])} opened it. "
            . "{$n($emergencySamples)} occupancy sample(s) were saved during an emergency and {$n($fast)} sample gap(s) were 5 minutes apart, confirming the faster recording used for drill reports. "
            . 'These records show how information was delivered and counted; they do not confirm that each person reached an assembly point safely, which the system does not verify.';

    // ---------- MAP ----------
    $geo = $conn->query('SELECT boundary_geojson, pathway_geojson FROM campus_geofences WHERE id = 1')->fetch_assoc();
    $fence = json_decode((string) ($geo['boundary_geojson'] ?? ''), true);
    $fencePoints = count($fence['coordinates'][0] ?? ($fence['geometry']['coordinates'][0] ?? []));
    $paths = json_decode((string) ($geo['pathway_geojson'] ?? ''), true);
    $pathCount = count($paths['features'] ?? []);
    $markers = [];
    foreach ($all('SELECT marker_type, COUNT(*) FROM campus_map_markers GROUP BY marker_type') as [$type, $count]) $markers[$type] = (int) $count;
    $hazards = (int) $one('SELECT COUNT(*) FROM campus_hazard_zones');
    $out['MAP'] = ['metrics' => [
        ['Campus fence points saved', $n($fencePoints), ['MAP-08']],
        ['Buffer zone outside the fence', PRESENCE_FENCE_BUFFER_METRES . ' m', ['MAP-09']],
        ['Walkway lines saved', $n($pathCount), ['MAP-06', 'MAP-11']],
        ['Assembly points · exits · first aid', $n($markers['assembly'] ?? 0) . ' · ' . $n($markers['exit'] ?? 0) . ' · ' . $n($markers['first_aid'] ?? 0), ['MAP-02', 'MAP-03']],
        ['Danger areas saved now', $n($hazards), ['MAP-04']],
    ]];
    $out['MAP']['finding'] = "The saved campus map has a fence of {$n($fencePoints)} points with a " . PRESENCE_FENCE_BUFFER_METRES . " m buffer zone, {$n($pathCount)} walkway line(s), {$n($markers['assembly'] ?? 0)} assembly point(s), {$n($markers['exit'] ?? 0)} exit(s) and {$n($hazards)} danger area(s). "
        . 'Routing, gate closures, location permission and GPS accuracy are not stored as results, so the MAP scenarios are evidenced by hand with screenshots; any evacuation times from the built-in simulation are model outputs, not measured walking times.';

    // ---------- NOT ----------
    $ann = $all('SELECT COUNT(*), SUM(recipient_count), SUM(app_count), SUM(push_sent), SUM(push_failed), SUM(push_count) FROM campus_announcements WHERE created_at >= ? AND created_at < ?', $range)[0];
    $notes = $all('SELECT COUNT(*), SUM(seen_at IS NOT NULL), SUM(opened_at IS NOT NULL) FROM user_notifications WHERE created_at >= ? AND created_at < ?', $range)[0];
    $receipts = array_map(static fn($r) => (float) $r[0], $all('SELECT delay_ms FROM push_receipts WHERE received_at >= ? AND received_at < ? AND delay_ms IS NOT NULL', $range));
    $tokens = (int) $one('SELECT COUNT(*) FROM user_push_tokens');
    $secs = static fn(?float $v) => $v === null ? '—' : ($v < 1000 ? round($v) . ' ms' : round($v / 1000, 1) . ' s');
    $out['NOT'] = ['metrics' => [
        ['Campus alerts sent · people targeted', $n($ann[0]) . ' · ' . $n($ann[1]), ['NOT-01', 'NOT-02', 'NOT-03']],
        ['In-app notices created · seen · opened', $n($notes[0]) . ' · ' . $n($notes[1]) . ' · ' . $n($notes[2]), ['NOT-01', 'NOT-10']],
        ['Push messages sent · failed (of attempted)', $n($ann[3]) . ' · ' . $n($ann[4]) . ' (' . $n($ann[5]) . ')', ['NOT-04', 'NOT-05', 'NOT-09'], (int) $ann[4] ? 'warn' : null],
        ['Phones that reported receiving a push · median delay', $n(count($receipts)) . ' · ' . $secs(test_checklist_percentile($receipts, .5)), ['NOT-04', 'NOT-05']],
        ['Phones registered for push now', $n($tokens), ['NOT-11']],
    ]];
    $out['NOT']['finding'] = (int) $ann[0] === 0 && (int) $notes[0] === 0
        ? "No alerts or notifications were sent from {$period}. Send a labeled test alert to a test-only audience, then measure again."
        : "From {$period}, staff sent {$n($ann[0])} campus alert(s) targeting {$n($ann[1])} recipient(s). The system created {$n($notes[0])} in-app notice(s); {$n($notes[1])} were seen ({$pct((int) $notes[1], (int) $notes[0])}) and {$n($notes[2])} opened ({$pct((int) $notes[2], (int) $notes[0])}). "
            . "Of {$n($ann[5])} push message(s) attempted, {$n($ann[3])} were accepted by the push service and {$n($ann[4])} failed. "
            . (count($receipts) ? "{$n(count($receipts))} phone(s) confirmed receiving a push, with a median delay of {$secs(test_checklist_percentile($receipts, .5))}. " : 'No phone receipts were recorded, so device delivery must be confirmed by hand. ')
            . 'A push accepted by the service is not the same as a notice shown on the phone; display under closed-app, offline and denied-permission conditions is checked by hand (NOT-06 to NOT-08).';

    // ---------- AUTH ----------
    $logins = [];
    foreach ($all('SELECT account_type, succeeded, COUNT(*) FROM authentication_attempts WHERE attempted_at >= ? AND attempted_at < ? GROUP BY account_type, succeeded', $range) as [$type, $ok, $count]) $logins[$type][(int) $ok] = (int) $count;
    $locks = (int) $one("SELECT COUNT(*) FROM admin_audit_logs WHERE action = 'admin_login_locked' AND created_at >= ? AND created_at < ?", $range);
    $linked = (int) $one('SELECT COUNT(*) FROM admins WHERE linked_user_id IS NOT NULL');
    $sharedEmail = (int) $one('SELECT COUNT(*) FROM (SELECT email FROM users WHERE deleted_at IS NULL GROUP BY email HAVING COUNT(*) > 1) x');
    $wrongBadge = (int) $one("SELECT COUNT(*) FROM admins a JOIN users u ON u.id = a.linked_user_id WHERE u.account_role <> 'employee'");
    $out['AUTH'] = ['metrics' => [
        ['Campus sign-ins: succeeded · failed', $n($logins['user'][1] ?? 0) . ' · ' . $n($logins['user'][0] ?? 0), ['AUTH-04']],
        ['Staff sign-ins: succeeded · failed', $n($logins['admin'][1] ?? 0) . ' · ' . $n($logins['admin'][0] ?? 0), ['AUTH-04', 'AUTH-10']],
        ['Staff accounts paused after failed attempts', $n($locks), ['AUTH-10']],
        ['Staff with a linked personal profile', $n($linked), ['AUTH-04', 'AUTH-06']],
        ['Linked profiles not marked Employee (should be 0)', $n($wrongBadge), ['AUTH-06'], $wrongBadge ? 'bad' : 'good'],
        ['Email addresses shared by several accounts', $n($sharedEmail), ['AUTH-05']],
    ]];
    $out['AUTH']['finding'] = "From {$period}, campus accounts signed in successfully {$n($logins['user'][1] ?? 0)} time(s) with {$n($logins['user'][0] ?? 0)} failed attempt(s), and staff accounts {$n($logins['admin'][1] ?? 0)} time(s) with {$n($logins['admin'][0] ?? 0)} failed attempt(s); {$n($locks)} staff sign-in pause(s) were triggered by repeated wrong passwords. "
        . "{$n($linked)} staff account(s) have a personal profile, and {$n($wrongBadge)} of them are not marked as Employee. {$n($sharedEmail)} email address(es) are shared by more than one account; these stay separate identities, because an email never links accounts. "
        . 'Rejected staff-only requests, form-token checks and record-ID tampering (AUTH-07 to AUTH-09) are refused before anything is saved, so they leave no record and are evidenced by hand.';

    // ---------- ANA ----------
    $byReader = $all("SELECT reader_location, COUNT(*) FROM rfid_scans WHERE {$card} GROUP BY reader_location ORDER BY 2 DESC LIMIT 5", $range);
    $hours = $all("SELECT HOUR(scanned_at), COUNT(*) FROM rfid_scans WHERE {$card} GROUP BY 1 ORDER BY 2 DESC LIMIT 1", $range);
    $out['ANA'] = ['metrics' => [
        ['Entries · exits · unknown · flagged (card taps)', "{$n($entries)} · {$n($exits)} · {$n($unknown)} · {$n($flagged)}", ['ANA-01', 'ANA-02', 'ANA-06']],
        ['Phone rows kept apart from gate traffic', $n($phoneRows), ['ANA-04']],
        ['Busiest hour for gate taps', $hours ? date('g A', mktime((int) $hours[0][0], 0)) . ' (' . $n($hours[0][1]) . ' taps)' : '—', ['ANA-03']],
        ['Taps by reader', $byReader ? implode(', ', array_map(static fn($r) => ($r[0] ?: 'Main Gate') . ' ' . $n($r[1]), $byReader)) : '—', ['ANA-05']],
        ['Offline taps reported at their tap time', $n(count($synced)), ['ANA-09']],
    ]];
    $out['ANA']['finding'] = $taps === 0
        ? "No gate traffic was stored from {$period}, so analytics cannot be compared with stored records for this period."
        : "The stored records from {$period} give the independent totals to compare with Analytics: {$n($entries)} entries, {$n($exits)} exits, {$n($unknown)} unknown and {$n($flagged)} flagged taps. "
            . ($hours ? 'The busiest hour was ' . date('g A', mktime((int) $hours[0][0], 0)) . " with {$n($hours[0][1])} taps. " : '')
            . "{$n($phoneRows)} phone-marked row(s) are stored separately (source = phone) and are not counted as card-reader traffic. "
            . 'If the Analytics page shows the same totals for the same window, the report agrees with the database; any difference should be recorded with both values.';

    // ---------- PERF ----------
    $volume = [];
    foreach (['rfid_scans', 'users', 'occupancy_history', 'user_notifications', 'admin_audit_logs'] as $table) $volume[$table] = (int) $one("SELECT COUNT(*) FROM `{$table}`");
    $appMs = array_map(static fn($r) => (float) $r[0], $all('SELECT app_ms FROM campus_announcements WHERE created_at >= ? AND created_at < ? AND app_ms IS NOT NULL', $range));
    $out['PERF'] = ['metrics' => [
        ['Stored records: gate taps · accounts · occupancy samples', $n($volume['rfid_scans']) . ' · ' . $n($volume['users']) . ' · ' . $n($volume['occupancy_history']), ['PERF-02']],
        ['Stored notices · audit entries', $n($volume['user_notifications']) . ' · ' . $n($volume['admin_audit_logs']), ['PERF-02']],
        ['Live tap save time: median · 95th percentile', $ms(test_checklist_percentile($live, .5)) . ' · ' . $ms(test_checklist_percentile($live, .95)), ['PERF-05']],
        ['Offline taps synced (backlog size handled)', $n(count($synced)), ['PERF-03']],
        ['Time to deliver an alert in the app: median', $ms(test_checklist_percentile($appMs, .5)), ['PERF-05']],
    ]];
    $out['PERF']['finding'] = "At the time of measuring, the database holds {$n($volume['rfid_scans'])} gate tap record(s), {$n($volume['users'])} account(s) and {$n($volume['occupancy_history'])} occupancy sample(s). "
        . (count($live) ? "Within the period, the server saved a live gate tap in a median of {$ms(test_checklist_percentile($live, .5))} (95th percentile {$ms(test_checklist_percentile($live, .95))}). " : '')
        . (count($appMs) ? "Delivering an alert to everyone's in-app list took a median of {$ms(test_checklist_percentile($appMs, .5))}. " : '')
        . 'These are developer measurements on the current data size; load tests and participant tasks (PERF-01, PERF-04, PERF-06 to PERF-10) need a load tool or consenting participants and are recorded by hand.';

    // ---------- overall ----------
    $out['overall'] = "This summary is generated from the Campus Presence database for {$period}. In that period the system stored {$n($taps)} gate card taps ({$n($entries)} entries, {$n($exits)} exits, {$n($unknown)} unknown, {$n($flagged)} flagged), "
        . "{$n(count($synced))} offline tap(s) synced later, {$n($phoneRows)} phone-marked presence change(s), {$n(count($samples))} occupancy sample(s) and {$n($notes[0])} in-app notice(s). "
        . 'Card ownership is ' . ($dupCards === 0 ? 'unique (no card belongs to two accounts)' : "not unique for {$n($dupCards)} card(s)") . ', and ' . ($dupUuid === 0 ? 'no synced tap was stored twice' : "{$n($dupUuid)} synced tap(s) were stored twice") . '. '
        . 'These figures show what the software recorded; physical reader detection, headcount accuracy, push display on phones and participant tasks are evidenced separately in the manual checklist.';
    return $out;
}

/** The detail list behind each measure, in the same order as test_checklist_measure's metrics: [section => [key, …]]. */
function test_checklist_detail_keys(): array
{
    return [
        'RFID' => ['taps', 'recognized', 'people', 'unknown', 'flagged', 'save_time', 'banned', 'repeat_2min', 'repeat_cooldown', 'same_direction', 'readers'],
        'TEMP' => ['temp_now', 'temp_photo', 'temp_saved', 'temp_taps', 'temp_assigned', 'temp_assigned'],
        'OWN' => ['card_shared', 'card_linked', 'card_assigned', 'lost_reports', 'cards_disabled', 'cards_recovered'],
        'OFF' => ['synced', 'live', 'uuid_repeats', 'synced', 'synced'],
        'PRES' => ['phone_rows', 'phone_stretches', 'phone_changes', 'on_campus', 'recognized'],
        'OCC' => ['buildings', 'samples', 'sample_gaps', 'busiest_samples', 'emergency_samples'],
        'EMG' => ['emergencies', 'emergency_alerts', 'emergency_samples', 'sample_gaps'],
        'MAP' => ['fence', null, 'walkways', 'markers', 'hazards'],
        'NOT' => ['alerts', 'notices', 'alerts', 'push_receipts', 'push_tokens'],
        'AUTH' => ['signins_user', 'signins_staff', 'staff_paused', 'staff_linked', 'staff_linked', 'shared_emails'],
        'ANA' => ['taps', 'phone_rows', 'by_hour', 'readers', 'synced'],
        'PERF' => ['volume', 'volume', 'save_time', 'synced', 'alerts'],
    ];
}

/**
 * The records behind one measure, for [$from, $to]: ['title', 'columns', 'rows', 'note'], or null for an unknown key.
 * Names are censored and card numbers masked (this sits in the locked Advanced area; testers still recognise their own
 * test accounts); IP addresses are never shown. At most 500 rows.
 */
function test_checklist_detail(mysqli $conn, string $key, string $from, string $to): ?array
{
    $start = $from . ' 00:00:00';
    $end = date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00';
    $limit = 500;
    $rows = static function (string $sql, array $params = []) use ($conn): array {
        $stmt = $conn->prepare($sql);
        if ($params) $stmt->bind_param(str_repeat('s', count($params)), ...$params);
        $stmt->execute();
        return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    };
    $range = [$start, $end];
    $when = static fn(?string $at) => $at ? date('M j, g:i:s A', strtotime($at)) : '—';
    $who = static function (?string $first, ?string $last, ?string $temp = null): string {
        if ($temp !== null && $temp !== '') return name_censored($temp) . ' (temporary)';
        $name = trim(($first ?? '') . ' ' . ($last ?? ''));
        return $name !== '' ? name_censored($name) : '—';
    };
    $card = static fn(?string $number) => $number ? rfid_mask_text($number) : '—';
    $yes = static fn($v) => $v ? 'Yes' : 'No';
    $outcome = static fn(array $r) => ucfirst((string) $r['result']) . ($r['direction'] ? ' · ' . ucfirst($r['direction']) : '');
    // Gate taps with the person behind each (censored), used by several lists.
    $tapSql = static fn(string $where, string $order = 's.scanned_at, s.id', int $max = 500) => "SELECT s.scanned_at, s.result, s.direction, s.reader_location, s.rfid_number,
        s.processing_duration_ms, s.synced_at, s.user_id, s.temporary_profile_id, u.first_name, u.last_name, t.full_name AS temp_name
        FROM rfid_scans s LEFT JOIN users u ON u.id = s.user_id LEFT JOIN temporary_rfid_profiles t ON t.id = s.temporary_profile_id
        WHERE s.source = 'card' AND s.scanned_at >= ? AND s.scanned_at < ? AND {$where} ORDER BY {$order} LIMIT {$max}";
    $tapRow = static fn(array $r) => [$when($r['scanned_at']), $who($r['first_name'], $r['last_name'], $r['temp_name']), $card($r['rfid_number']), $outcome($r),
        $r['reader_location'] ?: 'Main Gate', $r['processing_duration_ms'] !== null ? round((float) $r['processing_duration_ms'], 1) . ' ms' : '—'];
    $tapCols = ['Time', 'Person', 'Card', 'Result', 'Reader', 'Save time'];
    $taps = static fn(string $title, string $where, string $order = 's.scanned_at, s.id', string $note = '') => [$title, $tapCols, array_map($tapRow, $rows($tapSql($where, $order), $range)), $note];
    $result = null;

    switch ($key) {
        case 'taps': $result = $taps('Every gate card tap', '1 = 1'); break;
        case 'recognized': $result = $taps('Recognized entries and exits', "s.result = 'recognized'"); break;
        case 'unknown': $result = $taps('Unrecognized taps', "s.result = 'unrecognized'"); break;
        case 'flagged': $result = $taps('Flagged taps (missing or blocked cards)', "s.result = 'flagged'"); break;
        case 'save_time': $result = $taps('Live taps, slowest save first', 's.processing_duration_ms IS NOT NULL', 's.processing_duration_ms DESC', 'Server processing time only, not the wait at the gate.'); break;
        case 'banned': $result = $taps('Recognized taps by accounts that are banned now', "s.result = 'recognized' AND u.is_banned = 1"); break;
        case 'temp_taps': $result = $taps('Recognized taps by temporary users', "s.result = 'recognized' AND s.temporary_profile_id IS NOT NULL"); break;
        case 'live': $result = $taps('Taps saved live (not synced later)', 's.synced_at IS NULL'); break;
        case 'people':
            $list = $rows("SELECT MAX(u.first_name) AS first_name, MAX(u.last_name) AS last_name, MAX(t.full_name) AS temp_name, SUM(s.direction = 'entry') AS entries, SUM(s.direction = 'exit') AS exits, MAX(s.scanned_at) AS last_tap
                FROM rfid_scans s LEFT JOIN users u ON u.id = s.user_id LEFT JOIN temporary_rfid_profiles t ON t.id = s.temporary_profile_id
                WHERE s.source = 'card' AND s.result = 'recognized' AND (s.user_id IS NOT NULL OR s.temporary_profile_id IS NOT NULL) AND s.scanned_at >= ? AND s.scanned_at < ? GROUP BY s.user_id, s.temporary_profile_id ORDER BY last_tap DESC LIMIT {$limit}", $range);
            $result = ['People with recognized taps', ['Person', 'Entries', 'Exits', 'Last tap'], array_map(static fn($r) => [$who($r['first_name'], $r['last_name'], $r['temp_name']), (int) $r['entries'], (int) $r['exits'], $when($r['last_tap'])], $list)];
            break;
        case 'repeat_2min':
        case 'repeat_cooldown':
            $max = $key === 'repeat_2min' ? 120 : SCAN_REPEAT_COOLDOWN_SECONDS - 1;
            $list = []; $prev = null;
            foreach ($rows($tapSql('1 = 1', 's.rfid_number, s.scanned_at, s.id', 50000), $range) as $r) {
                if ($prev && $prev['rfid_number'] === $r['rfid_number'] && ($gap = strtotime($r['scanned_at']) - strtotime($prev['scanned_at'])) <= $max) {
                    $list[] = [$who($r['first_name'], $r['last_name'], $r['temp_name']), $card($r['rfid_number']), $when($prev['scanned_at']), $when($r['scanned_at']), $gap . ' s', $outcome($r)];
                    if (count($list) >= $limit) break;
                }
                $prev = $r;
            }
            $result = [$key === 'repeat_2min' ? 'Same card again within 2 minutes' : 'Same card again within the ' . SCAN_REPEAT_COOLDOWN_SECONDS . '-second cooldown', ['Person', 'Card', 'First tap', 'Next tap', 'Gap', 'Next tap was'], $list];
            break;
        case 'same_direction':
            $list = []; $prev = null;
            foreach ($rows($tapSql("s.result = 'recognized' AND s.direction IN ('entry', 'exit')", 'COALESCE(s.user_id, 0), COALESCE(s.temporary_profile_id, 0), s.scanned_at, s.id', 50000), $range) as $r) {
                $person = ($r['user_id'] ?? '') . '|' . ($r['temporary_profile_id'] ?? '');
                if ($prev && $prev['person'] === $person && $prev['direction'] === $r['direction']) {
                    $list[] = [$who($r['first_name'], $r['last_name'], $r['temp_name']), ucfirst($r['direction']) . ' twice', $when($prev['scanned_at']), $when($r['scanned_at']), $r['reader_location'] ?: 'Main Gate'];
                    if (count($list) >= $limit) break;
                }
                $prev = $r + ['person' => $person];
            }
            $result = ['Same direction twice in a row', ['Person', 'What', 'First tap', 'Second tap', 'Reader'], $list, 'Usually manual Entry/Exit mode or a missed tap in between.'];
            break;
        case 'readers':
            $result = ['Taps by reader', ['Reader', 'Taps', 'Entries', 'Exits', 'Unknown or flagged'], array_map(static fn($r) => [$r['reader'] ?: 'Main Gate', (int) $r['n'], (int) $r['entries'], (int) $r['exits'], (int) $r['other']],
                $rows("SELECT reader_location AS reader, COUNT(*) AS n, SUM(direction = 'entry' AND result = 'recognized') AS entries, SUM(direction = 'exit' AND result = 'recognized') AS exits, SUM(result <> 'recognized') AS other
                    FROM rfid_scans WHERE source = 'card' AND scanned_at >= ? AND scanned_at < ? GROUP BY reader_location ORDER BY n DESC", $range))];
            break;
        case 'by_hour':
            $result = ['Gate taps by hour', ['Hour', 'Taps', 'Entries', 'Exits'], array_map(static fn($r) => [date('g A', mktime((int) $r['h'], 0)), (int) $r['n'], (int) $r['entries'], (int) $r['exits']],
                $rows("SELECT HOUR(scanned_at) AS h, COUNT(*) AS n, SUM(direction = 'entry' AND result = 'recognized') AS entries, SUM(direction = 'exit' AND result = 'recognized') AS exits
                    FROM rfid_scans WHERE source = 'card' AND scanned_at >= ? AND scanned_at < ? GROUP BY h ORDER BY h", $range))];
            break;
        case 'temp_now':
        case 'temp_photo':
            $list = $rows("SELECT t.full_name, t.course, t.year_level, t.rfid_number, t.profile_picture, t.created_at,
                (SELECT COUNT(*) FROM rfid_scans s WHERE s.temporary_profile_id = t.id AND s.result = 'recognized') AS taps FROM temporary_rfid_profiles t
                WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.rfid_number = t.rfid_number AND u.deleted_at IS NULL)" . ($key === 'temp_photo' ? ' AND t.profile_picture IS NOT NULL' : '') . " ORDER BY t.created_at DESC LIMIT {$limit}");
            $result = [$key === 'temp_photo' ? 'Temporary users with a picture' : 'Temporary users not yet assigned', ['Name', 'Course & year', 'Card', 'Picture', 'Taps', 'Added'],
                array_map(static fn($r) => [name_censored((string) $r['full_name']), temporary_course_label($r) ?: '—', $card($r['rfid_number']), $yes($r['profile_picture']), (int) $r['taps'], $when($r['created_at'])], $list), 'Now, whatever the dates.'];
            break;
        case 'temp_saved':
        case 'temp_assigned':
        case 'card_assigned':
        case 'staff_paused':
        case 'emergencies':
            $actions = ['temp_saved' => "'temporary_rfid_saved'", 'temp_assigned' => "'temporary_rfid_transferred'", 'card_assigned' => "'rfid_card_assigned'", 'staff_paused' => "'admin_login_locked'", 'emergencies' => "'campus_emergency_started', 'campus_emergency_ended'"][$key];
            $title = ['temp_saved' => 'Temporary details saved', 'temp_assigned' => 'Temporary users assigned to an account (taps moved)', 'card_assigned' => 'Cards assigned by staff', 'staff_paused' => 'Staff sign-in pauses', 'emergencies' => 'Emergencies started and ended'][$key];
            $list = $rows("SELECT l.created_at, l.action, l.details, a.username FROM admin_audit_logs l LEFT JOIN admins a ON a.id = l.admin_id WHERE l.action IN ({$actions}) AND l.created_at >= ? AND l.created_at < ? ORDER BY l.created_at LIMIT {$limit}", $range);
            $result = [$title, ['Time', 'What', 'By staff', 'Details'], array_map(static function ($r) use ($when) {
                $details = array_intersect_key(json_decode((string) $r['details'], true) ?: [], array_flip(['card', 'taps_moved', 'notified', 'setup', 'audience', 'replaced']));
                $text = implode(' · ', array_map(static fn($k, $v) => str_replace('_', ' ', $k) . ': ' . (is_bool($v) ? ($v ? 'yes' : 'no') : (is_scalar($v) ? $v : json_encode($v))), array_keys($details), $details));
                return [$when($r['created_at']), ucfirst(str_replace('_', ' ', (string) $r['action'])), $r['username'] ? name_censored((string) $r['username']) : '—', $text ?: '—'];
            }, $list)];
            break;
        case 'card_shared':
            $result = ['Cards linked to more than one account', ['Card', 'Accounts'], array_map(static fn($r) => [$card($r['rfid_number']), (int) $r['n']],
                $rows("SELECT rfid_number, COUNT(*) AS n FROM users WHERE COALESCE(rfid_number, '') <> '' AND deleted_at IS NULL GROUP BY rfid_number HAVING n > 1")), 'Should be empty.'];
            break;
        case 'card_linked':
            $result = ['Accounts with a card linked', ['Person', 'Role', 'Card'], array_map(static fn($r) => [$who($r['first_name'], $r['last_name']), ucfirst((string) $r['account_role']), $card($r['rfid_number'])],
                $rows("SELECT first_name, last_name, account_role, rfid_number FROM users WHERE COALESCE(rfid_number, '') <> '' AND deleted_at IS NULL ORDER BY first_name LIMIT {$limit}")), 'Now, whatever the dates.'];
            break;
        case 'lost_reports':
        case 'cards_disabled':
        case 'cards_recovered':
            $where = ['lost_reports' => 'r.created_at >= ? AND r.created_at < ?', 'cards_disabled' => 'r.card_disabled = 1', 'cards_recovered' => 'r.recovered_at >= ? AND r.recovered_at < ?'][$key];
            $list = $rows("SELECT r.created_at, r.rfid_number, r.status, r.card_disabled, r.recovered_at, r.replacement_rfid_number, u.first_name, u.last_name FROM security_reports r LEFT JOIN users u ON u.id = r.user_id
                WHERE r.report_type = 'lost_id' AND {$where} ORDER BY r.created_at LIMIT {$limit}", $key === 'cards_disabled' ? [] : $range);
            $result = [['lost_reports' => 'Missing-ID reports', 'cards_disabled' => 'Cards disabled now', 'cards_recovered' => 'Missing cards recovered or replaced'][$key], ['Reported', 'Owner', 'Card', 'Status', 'Disabled', 'Recovered', 'Replacement card'],
                array_map(static fn($r) => [$when($r['created_at']), $r['first_name'] ? $who($r['first_name'], $r['last_name']) : 'Unknown card (flagged by staff)', $card($r['rfid_number']), ucfirst((string) $r['status']), $yes($r['card_disabled']), $when($r['recovered_at']), $card($r['replacement_rfid_number'])], $list)];
            break;
        case 'synced':
            $result = ['Taps saved offline and synced later', ['Tap time', 'Person', 'Card', 'Result', 'Synced at', 'Delay'], array_map(static function ($r) use ($when, $who, $card, $outcome) {
                $delay = strtotime($r['synced_at']) - strtotime($r['scanned_at']);
                return [$when($r['scanned_at']), $who($r['first_name'], $r['last_name'], $r['temp_name']), $card($r['rfid_number']), $outcome($r), $when($r['synced_at']), $delay < 120 ? $delay . ' s' : round($delay / 60) . ' min'];
            }, $rows($tapSql('s.synced_at IS NOT NULL'), $range)), 'Reports use the tap time, not the sync time.'];
            break;
        case 'uuid_repeats':
            $result = ['Tap IDs stored more than once', ['Tap ID', 'Rows'], array_map(static fn($r) => [substr((string) $r['client_uuid'], 0, 8) . '…', (int) $r['n']],
                $rows("SELECT client_uuid, COUNT(*) AS n FROM rfid_scans WHERE source = 'card' AND client_uuid IS NOT NULL AND scanned_at >= ? AND scanned_at < ? GROUP BY client_uuid HAVING n > 1", $range)), 'Should be empty.'];
            break;
        case 'phone_rows':
            $list = $rows("SELECT s.scanned_at, s.direction, u.first_name, u.last_name FROM rfid_scans s LEFT JOIN users u ON u.id = s.user_id WHERE s.source = 'phone' AND s.scanned_at >= ? AND s.scanned_at < ? ORDER BY s.scanned_at LIMIT {$limit}", $range);
            $result = ['Phone-marked entries and exits', ['Time', 'Person', 'Phone saw'], array_map(static fn($r) => [$when($r['scanned_at']), $who($r['first_name'], $r['last_name']), $r['direction'] === 'exit' ? 'Left campus' : 'Arrived on campus'], $list)];
            break;
        case 'phone_stretches':
            $list = $rows("SELECT g.inside, g.started_at, g.last_seen_at, u.first_name, u.last_name FROM user_geo_events g JOIN users u ON u.id = g.user_id WHERE g.started_at < ? AND g.last_seen_at >= ? ORDER BY g.started_at LIMIT {$limit}", [$end, $start]);
            $result = ['Phone inside / outside stretches', ['Person', 'Side', 'From', 'Last seen'], array_map(static fn($r) => [$who($r['first_name'], $r['last_name']), $r['inside'] ? 'Inside' : 'Outside', $when($r['started_at']), $when($r['last_seen_at'])], $list)];
            break;
        case 'phone_changes':
            $list = $rows("SELECT DATE(s.scanned_at) AS day, COUNT(*) AS n, MAX(u.first_name) AS first_name, MAX(u.last_name) AS last_name FROM rfid_scans s LEFT JOIN users u ON u.id = s.user_id
                WHERE s.source = 'phone' AND s.scanned_at >= ? AND s.scanned_at < ? GROUP BY s.user_id, day HAVING n > 4 ORDER BY n DESC", $range);
            $result = ['People with more than 4 phone changes in a day', ['Person', 'Day', 'Changes'], array_map(static fn($r) => [$who($r['first_name'], $r['last_name']), date('M j, Y', strtotime($r['day'])), (int) $r['n']], $list), 'Should be empty or small; many changes suggest GPS drift near the fence.'];
            break;
        case 'on_campus':
            require_once __DIR__ . '/campus_alerts.php';
            $list = $rows('SELECT u.first_name, u.last_name, u.account_role FROM users u WHERE u.deleted_at IS NULL AND ' . alert_on_campus_sql() . " ORDER BY u.first_name LIMIT {$limit}");
            $result = ['On campus now', ['Person', 'Role'], array_map(static fn($r) => [$who($r['first_name'], $r['last_name']), ucfirst((string) $r['account_role'])], $list), 'Now, whatever the dates.'];
            break;
        case 'buildings':
            $result = ['Buildings set up', ['Building', 'Capacity', 'Door readers'], array_map(static fn($r) => [$r['name'], (int) $r['capacity'] ?: 'No limit', implode(', ', array_map('strval', (array) (json_decode((string) $r['readers_json'], true) ?: []))) ?: '—'],
                $rows('SELECT name, capacity, readers_json FROM campus_buildings ORDER BY name'))];
            break;
        case 'samples':
        case 'busiest_samples':
        case 'emergency_samples':
            $where = $key === 'emergency_samples' ? ' AND is_emergency = 1' : '';
            $order = $key === 'busiest_samples' ? 'total DESC, slot_at LIMIT 20' : "slot_at LIMIT {$limit}";
            $list = $rows("SELECT slot_at, total, is_emergency, data_json FROM occupancy_history WHERE slot_at >= ? AND slot_at < ?{$where} ORDER BY {$order}", $range);
            $result = [['samples' => 'Saved occupancy samples', 'busiest_samples' => 'The 20 busiest saved moments', 'emergency_samples' => 'Samples saved during an emergency'][$key], ['Time', 'On campus', 'In buildings', 'On the grounds', 'Emergency'],
                array_map(static function ($r) use ($when, $yes) { $d = json_decode((string) $r['data_json'], true) ?: []; return [$when($r['slot_at']), (int) $r['total'], (int) ($d['inBuildings'] ?? 0), (int) ($d['grounds'] ?? 0), $yes($r['is_emergency'])]; }, $list)];
            break;
        case 'sample_gaps':
            $list = []; $prev = null;
            foreach ($rows('SELECT slot_at, is_emergency FROM occupancy_history WHERE slot_at >= ? AND slot_at < ? ORDER BY slot_at', $range) as $r) {
                if ($prev) {
                    $gap = (strtotime($r['slot_at']) - strtotime($prev)) / 60;
                    $list[] = [$when($prev), $when($r['slot_at']), round($gap) . ' min', $r['is_emergency'] ? 'Emergency' : ($gap <= 6 ? 'Fast (5 min)' : ($gap > 20 ? 'Gap' : 'Normal'))];
                    if (count($list) >= $limit) break;
                }
                $prev = $r['slot_at'];
            }
            $result = ['Time between saved samples', ['From', 'To', 'Gap', 'Kind'], $list, 'Normal is 15 minutes, 5 during an emergency or a drill. A longer gap means nobody had the site open to save it.'];
            break;
        case 'emergency_alerts':
        case 'notices':
            $where = $key === 'emergency_alerts' ? " AND n.title LIKE 'Emergency mode is on%'" : '';
            $list = $rows("SELECT n.created_at, n.title, n.seen_at, n.opened_at, u.first_name, u.last_name FROM user_notifications n LEFT JOIN users u ON u.id = n.user_id WHERE n.created_at >= ? AND n.created_at < ?{$where} ORDER BY n.created_at LIMIT {$limit}", $range);
            $result = [$key === 'emergency_alerts' ? 'Emergency alerts in the app' : 'In-app notices', ['Sent', 'To', 'Title', 'Seen', 'Opened'], array_map(static fn($r) => [$when($r['created_at']), $who($r['first_name'], $r['last_name']), mb_strimwidth((string) $r['title'], 0, 60, '…'), $when($r['seen_at']), $when($r['opened_at'])], $list)];
            break;
        case 'fence':
            $geo = json_decode((string) ($conn->query('SELECT boundary_geojson FROM campus_geofences WHERE id = 1')->fetch_assoc()['boundary_geojson'] ?? ''), true);
            $points = $geo['coordinates'][0] ?? [];
            $result = ['Campus fence points', ['Point', 'Latitude', 'Longitude'], array_map(static fn($p, $i) => [$i + 1, round((float) $p[1], 6), round((float) $p[0], 6)], $points, array_keys($points)), 'The saved fence, now. A ' . PRESENCE_FENCE_BUFFER_METRES . ' m buffer zone lies outside it.'];
            break;
        case 'walkways':
            $features = (json_decode((string) ($conn->query('SELECT pathway_geojson FROM campus_geofences WHERE id = 1')->fetch_assoc()['pathway_geojson'] ?? ''), true) ?: [])['features'] ?? [];
            $result = ['Walkway lines', ['Line', 'Points'], array_map(static fn($f, $i) => [$f['properties']['name'] ?? 'Line ' . ($i + 1), count($f['geometry']['coordinates'] ?? [])], $features, array_keys($features))];
            break;
        case 'markers':
            $result = ['Map points', ['Name', 'Type', 'Status', 'Capacity', 'Public'], array_map(static fn($r) => [$r['name'], ucfirst(str_replace('_', ' ', (string) $r['marker_type'])), ucfirst((string) $r['status']), (int) $r['capacity'] ?: '—', $yes($r['is_public'])],
                $rows('SELECT name, marker_type, status, capacity, is_public FROM campus_map_markers ORDER BY marker_type, name'))];
            break;
        case 'hazards':
            $result = ['Danger areas', ['Name', 'Type', 'Note', 'Added'], array_map(static fn($r) => [$r['name'], ucfirst((string) $r['hazard_type']), $r['note'] ?: '—', $when($r['created_at'])], $rows('SELECT name, hazard_type, note, created_at FROM campus_hazard_zones ORDER BY created_at'))];
            break;
        case 'alerts':
            $list = $rows("SELECT created_at, title, audience_label, recipient_role, recipient_count, push_sent, push_failed, app_ms FROM campus_announcements WHERE created_at >= ? AND created_at < ? ORDER BY created_at LIMIT {$limit}", $range);
            $result = ['Campus alerts sent', ['Sent', 'Title', 'Audience', 'Recipients', 'Push sent · failed', 'In-app delivery'],
                array_map(static fn($r) => [$when($r['created_at']), mb_strimwidth((string) $r['title'], 0, 50, '…'), $r['audience_label'] ?: ucfirst((string) $r['recipient_role']), (int) $r['recipient_count'], (int) $r['push_sent'] . ' · ' . (int) $r['push_failed'], $r['app_ms'] !== null ? round((float) $r['app_ms']) . ' ms' : '—'], $list)];
            break;
        case 'push_receipts':
            $list = $rows("SELECT r.received_at, r.delay_ms, a.title FROM push_receipts r LEFT JOIN campus_announcements a ON a.id = r.announcement_id WHERE r.received_at >= ? AND r.received_at < ? ORDER BY r.received_at LIMIT {$limit}", $range);
            $result = ['Phones that confirmed a push', ['Received', 'Alert', 'Delay'], array_map(static fn($r) => [$when($r['received_at']), mb_strimwidth((string) ($r['title'] ?? '—'), 0, 50, '…'), $r['delay_ms'] !== null ? round((float) $r['delay_ms'] / 1000, 1) . ' s' : '—'], $list), 'Phones are anonymous here.'];
            break;
        case 'push_tokens':
            $list = $rows("SELECT t.created_at, t.last_seen, u.first_name, u.last_name FROM user_push_tokens t LEFT JOIN users u ON u.id = t.user_id ORDER BY t.last_seen DESC LIMIT {$limit}");
            $result = ['Phones registered for push', ['Person', 'Registered', 'Last seen'], array_map(static fn($r) => [$who($r['first_name'], $r['last_name']), $when($r['created_at']), $when($r['last_seen'])], $list), 'Now, whatever the dates.'];
            break;
        case 'signins_user':
        case 'signins_staff':
            $type = $key === 'signins_user' ? 'user' : 'admin';
            $list = $rows("SELECT attempted_at, username, succeeded FROM authentication_attempts WHERE account_type = '{$type}' AND attempted_at >= ? AND attempted_at < ? ORDER BY attempted_at LIMIT {$limit}", $range);
            $result = [$type === 'user' ? 'Campus sign-in attempts' : 'Staff sign-in attempts', ['Time', 'Username', 'Result'], array_map(static fn($r) => [$when($r['attempted_at']), name_censored((string) $r['username']), $r['succeeded'] ? 'Signed in' : 'Wrong password or blocked'], $list), 'IP addresses are not shown.'];
            break;
        case 'staff_linked':
            $list = $rows('SELECT a.username, a.role, u.first_name, u.last_name, u.account_role FROM admins a JOIN users u ON u.id = a.linked_user_id ORDER BY a.role, a.username');
            $result = ['Staff with a personal profile', ['Staff account', 'Staff role', 'Profile', 'Profile role'], array_map(static fn($r) => [name_censored((string) $r['username']), strtoupper((string) $r['role']), $who($r['first_name'], $r['last_name']), ucfirst((string) $r['account_role'])], $list), 'Every profile role should be Employee.'];
            break;
        case 'shared_emails':
            $result = ['Email addresses shared by several accounts', ['Email', 'Accounts'], array_map(static fn($r) => [campus_mask_email((string) $r['email']), (int) $r['n']],
                $rows('SELECT email, COUNT(*) AS n FROM users WHERE deleted_at IS NULL GROUP BY email HAVING n > 1 ORDER BY n DESC')), 'They stay separate accounts; an email never links them.'];
            break;
        case 'volume':
            $list = [];
            foreach (['rfid_scans' => 'Gate taps', 'users' => 'Accounts', 'temporary_rfid_profiles' => 'Temporary users', 'occupancy_history' => 'Occupancy samples', 'user_notifications' => 'In-app notices',
                'campus_announcements' => 'Campus alerts', 'security_reports' => 'Security reports', 'admin_audit_logs' => 'Audit entries', 'user_geo_events' => 'Phone stretches'] as $table => $label) {
                $list[] = [$label, number_format((int) $conn->query("SELECT COUNT(*) FROM `{$table}`")->fetch_row()[0])];
            }
            $result = ['Stored records', ['Records', 'Count'], $list, 'Now, whatever the dates.'];
            break;
    }
    if (!$result) return null;
    [$title, $columns, $list] = $result;
    return ['title' => $title, 'columns' => $columns, 'rows' => $list, 'note' => trim(($result[3] ?? '') . (count($list) >= $limit ? " Showing the first {$limit}." : ''))];
}
