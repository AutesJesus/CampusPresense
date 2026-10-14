# Campus Presence — Figma Make redesign prompt

Redesign Campus Presence as a polished, responsive campus RFID attendance and security portal. Create a cohesive design for both **Admin** and **User** roles. Preserve the product’s real feature set and terminology; focus on making the experience easier to scan, calmer, and more consistent rather than inventing new workflows.

## Visual direction

- Use a restrained palette of charcoal, soft muted red, warm white, and neutral gray. Reserve stronger reds for urgent security states and destructive actions.
- Keep the existing product typography direction: Segoe UI or a close sans-serif fallback.
- Use generous, consistent spacing; clear heading hierarchy; rounded cards; subtle borders and shadows; and concise labels.
- Use one consistent line-icon style for navigation, actions, and status indicators. Pair icons with text labels where clarity matters.
- Provide accessible contrast, visible focus states, readable form controls, and responsive desktop, tablet, and mobile layouts.
- Include light and dark appearance variants while preserving the same hierarchy and status colors.

## Shared shell and components

Create reusable patterns for role-based side navigation, top bars, page titles, breadcrumbs where useful, buttons, form fields, search/filter bars, data tables, status badges, confirmation dialogs, empty states, alert banners, profile avatars, and notification switches. Keep admin and user navigation distinct but visually related.

## Admin experience

1. **Dashboard:** scan activity summary, recognized and unrecognized reads, flagged missing-ID scans, recent activity, and clear paths to the scanner and security logs.
2. **RFID Scanner:** prominent scan/entry field, reader location, and an immediate scan-result panel. Show the cardholder’s profile photo, name, department/course, RFID status, result, scan time, and location. Make “Flagged — Missing ID” unmistakable and visually distinct from recognized and unrecognized results.
3. **Security Logs:** filterable missing-ID and unauthorized-scan reports, readable report details, scan history, and status controls. Surface repeated scans of a blocked RFID for review.
4. **User Management:** searchable user list and a manage view with editable profile fields, activity/history, flag and ban controls, and a clearly separated delete action. Do not offer editing for email or password.
5. **Campus Alerts:** compose an important campus event, security update, or emergency notice for users who opted into email notifications; show recent alerts and delivery counts.
6. **Admin Settings:** account profile, appearance, and security preferences.

## User experience

1. **Dashboard:** concise account summary, RFID status, recent scans, and shortcuts to settings and scanning history.
2. **Scanning History:** clear chronological scan list with readable recognized, unrecognized, and flagged states. Provide a focused “Report unauthorized scan” dialog with an optional explanation note.
3. **Settings:** profile details, a light/dark appearance control, and an email-notification switch. Explain that opted-in notifications include security alerts, important campus events, and emergency or disaster notices. Include email two-step sign-in with a short explanation that a verification code is sent to the account email.
4. **Missing ID:** a “Report missing ID” action opens a dialog asking when the card went missing, a reason or note, and whether to disable the RFID immediately. After submission, show a clear “Missing ID reported” state and the current card status. Provide a “Found the ID?” recovery dialog where the user can restore the previous RFID or enter a replacement; communicate that the reported number stays blocked when replaced.

## Sign-in and recovery

Design user login and registration screens with show/hide password controls, a “Forgot password?” link, a password-reset request screen, a choose-new-password screen, and a six-digit email verification screen for two-step sign-in. Use calm, clear confirmation and error states without exposing whether an email address belongs to an account.

## Interaction and delivery

Use realistic sample campus data and consistent date/time formatting. Include useful empty, loading, success, error, and disabled states for the core screens. Keep tables usable on small screens, avoid dense text, and make primary actions obvious. Create a coherent, editable Figma page organized into foundations/components and clearly named Admin and User screen sections. Do not include real credentials, personal data, or actual email addresses in the design.
