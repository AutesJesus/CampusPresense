# Secure administrator setup

Admin, Security and DRRM staff can open their own campus profile using **My user portal** in the staff console. The normal campus sign-in form accepts the exact same staff username and password as the staff console and opens the staff member's own personal profile. Both login forms validate against the staff account, so a staff password change applies to both. Staff sign-in passwords and two-step settings are managed in the staff Profile. Staff authentication, lockouts and two-step sign-in still apply. On the first visit, staff can create a personal employee profile or explicitly link the campus account already signed in on that browser. Existing links are reused; matching emails never link accounts. Scanner stations and view-only Adviser accounts retain their existing restrictions.

Email is contact information, not an identity key. Public registration rejects an email already used by a campus or staff account, whether verified or unverified. Existing shared-email accounts remain separate. Separate user and staff accounts may share an address, including unverified addresses. Staff setup creates a separate Employee profile even when another account uses its email; only an explicit link to an authenticated campus session joins accounts. Password reset requests with a shared email must include the intended username or student/employee number. Staff Profile also offers **Create separate campus profile** to detach an incorrect previous link without deleting the other account or its history.

Links recorded by the earlier email-only matcher are automatically detached on application startup, removing their staff badge. The repair uses the link's audit record; intentionally assigned staff profiles and later authenticated links are preserved. No campus accounts or scan records are deleted.

Personal sessions opened through staff sign-in are checked against the staff account and its linked campus profile on each protected request. Disabling staff access, changing to a restricted role, or removing the link ends this access. A linked campus account's existing password continues to work separately without granting staff permissions.

The application no longer creates a shared `admin` / `admin` account.

For a new installation, set these environment variables in the PowerShell window used to run the setup command, then clear them after setup:

    $env:CAMPUSPRESENSE_ADMIN_USERNAME = 'campus-admin'
    $env:CAMPUSPRESENSE_ADMIN_PASSWORD = 'use-a-unique-password-at-least-8-characters'
    & C:\xampp\php\php.exe scripts\bootstrap_admin.php
    Remove-Item Env:CAMPUSPRESENSE_ADMIN_USERNAME
    Remove-Item Env:CAMPUSPRESENSE_ADMIN_PASSWORD

Choose a unique password rather than using the example value. The database host, username, password, and database name can also be set with `CAMPUSPRESENSE_DB_HOST`, `CAMPUSPRESENSE_DB_USER`, `CAMPUSPRESENSE_DB_PASSWORD`, and `CAMPUSPRESENSE_DB_NAME`.

On an upgraded installation, the legacy `admin` / `admin` account is forced to change its password the next time it signs in. Set a password of at least 8 characters in Admin Settings before continuing.

## AWS message delivery

Email verification codes, password reset links, security alerts, and campus announcements use Amazon SES SMTP. Set these environment variables for Apache or the PHP service (never put credentials in files inside the website's public directory):

- `CAMPUSPRESENSE_AWS_REGION` = the AWS region used for messaging (default `ap-southeast-1`)
- `CAMPUSPRESENSE_SES_SMTP_USER` = the SES SMTP username for that region
- `CAMPUSPRESENSE_SES_SMTP_PASSWORD` = the SES SMTP password for that region (not an AWS secret access key)
- `CAMPUSPRESENSE_SES_FROM_EMAIL` = a sender address or domain verified in SES in that region
- `CAMPUSPRESENSE_SES_FROM_NAME` = `Campus Presence` (optional)
- `CAMPUSPRESENSE_SES_SMTP_HOST` = `email-smtp.<region>.amazonaws.com` (optional; derived from region)
- `CAMPUSPRESENSE_SES_SMTP_PORT` = `587` (optional)
- `CAMPUSPRESENSE_BASE_URL` = the deployed site URL, without a trailing slash

SES SMTP credentials are region-specific and separate from AWS account sign-in credentials. Verify the sender identity and request production sending access in SES before sending to arbitrary recipients; a new SES account may be restricted to verified recipients. Restart Apache after changing its environment.

If you prefer a PHP secrets file, store it outside the web document root (for example, `/etc/campus-presence/secrets.php` on Lightsail) and set `CAMPUSPRESENSE_PRIVATE_CONFIG` in Apache/the PHP service to its absolute path. The file should return an associative array containing the keys above. Example structure:

```php
<?php
return [
    'CAMPUSPRESENSE_AWS_REGION' => 'ap-southeast-1',
    'CAMPUSPRESENSE_SES_SMTP_USER' => 'your-ses-smtp-username',
    'CAMPUSPRESENSE_SES_SMTP_PASSWORD' => 'your-ses-smtp-password',
    'CAMPUSPRESENSE_SES_FROM_EMAIL' => 'your-verified-sender@example.com',
];
```

Restrict the file so only the server administrator and PHP/Apache account can read it. Do not commit or upload it with the site. Values already set in the server environment take precedence over this file.

The app also provides `campus_send_sms($phoneNumber, $message)` through Amazon SNS. No current screen or workflow sends SMS yet. Before calling it, configure `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, and, for temporary credentials, `AWS_SESSION_TOKEN`; grant only the SNS publish permission needed by the application. Phone numbers must be in E.164 format (for example, `+639...`). SMS sending can incur per-message charges and may require AWS account, country, or sender registration setup. Set AWS spend limits before enabling SMS workflows.

Email notification opt-in is for campus/security announcements; authentication codes and password reset messages are sent when requested regardless of that preference. The old Brevo SMTP key was present in the local application config; revoke/rotate that key in Brevo.
