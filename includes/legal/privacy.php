<?php /* privacy text, shown in the Terms / Privacy / About popup (see legal_dialog()). */ ?>
<p class="legal-updated">Last updated <?php echo e(LEGAL_UPDATED); ?> · Version <?php echo e(LEGAL_VERSION); ?></p>
<h2 class="legal-title">Privacy Notice</h2>
<p class="legal-lead">This notice explains what personal data Campus Presence collects, why, who can see it and how long it is kept, in line with the Data Privacy Act of 2012 (RA 10173).</p>
<p class="legal-pilot"><strong>Pilot test.</strong> Campus Presence is a student thesis project and is currently being pilot tested. It is run by its developers (the thesis group), who are responsible for the data collected during the pilot. Joining is voluntary, and you can leave at any time.</p>

<nav class="legal-toc" aria-label="On this page">
    <a href="#p-collect">1. What we collect</a>
    <a href="#p-why">2. Why we use it</a>
    <a href="#p-who">3. Who can see it</a>
    <a href="#p-services">4. Services we use</a>
    <a href="#p-location">5. Your location</a>
    <a href="#p-retention">6. How long we keep it</a>
    <a href="#p-security">7. How we protect it</a>
    <a href="#p-rights">8. Your rights</a>
    <a href="#p-contact">9. Contact the developers</a>
</nav>

<section id="p-collect">
    <h2>1. What we collect</h2>
    <dl class="legal-list">
        <dt>Account details</dt><dd>Username, name, student or employee number, email, phone number, department or course, year level, role, and your password (stored only as a one-way hash we cannot read).</dd>
        <dt>Sex</dt><dd>Male, female, or "prefer not to say", asked at sign-up.</dd>
        <dt>Accessibility / special assistance (optional)</dt><dd>Only if you choose to tell us: whether you are a person with disability (and the type of disability), pregnant, a senior citizen, have a temporary mobility limitation, or something else you describe, or "prefer not to say". Disability and pregnancy are <strong>sensitive personal information</strong> under the Data Privacy Act; we collect them only with your consent, when you tick them. You can change or remove them any time in your profile.</dd>
        <dt>Campus ID</dt><dd>Your RFID card number, and any lost or found card reports.</dd>
        <dt>Gate scans</dt><dd>Each time your card is tapped: the date, time, gate reader and whether it was an entry or exit.</dd>
        <dt>Sign-in records</dt><dd>Sign-in attempts with the time and network (IP) address, and email verification codes (stored hashed, expiring after 10 minutes), used to protect your account.</dd>
        <dt>Safety reports</dt><dd>Reports and messages you send through the portal.</dd>
        <dt>Usability survey (optional)</dt><dd>If you fill in "Rate Campus Presence": your answers to its ten statements, the score they make, and an optional comment. It is kept with your account so you can change your answers; results are reported only as totals and averages, never per person.</dd>
        <dt>Pilot tester credit (optional)</dt><dd>If you choose to be thanked in the credits: the name you pick (your own or a nickname). It is shown publicly on the About page with the other pilot testers. You can change or remove it any time in Profile, and administrators may edit or hide a name that isn't suitable.</dd>
        <dt>Portal use</dt><dd>Which portal pages you open and when you use a few safety features (hotline Call, Text or Copy, "Route to safety", the test point). Only the action and the time are kept, never the number you dialled or where you are.</dd>
    </dl>
</section>

<section id="p-why">
    <h2>2. Why we use it</h2>
    <ul>
        <li>To record campus attendance and know who is on campus.</li>
        <li>To keep people safe: estimating building occupancy and running roll calls during emergencies and drills, and sending campus alerts.</li>
        <li>If you shared an accessibility or special assistance need: so campus safety staff can prioritise helping you in an emergency or evacuation, and to show <strong>counts</strong> (for example, how many people needing assistance are in a building) on the occupancy and heat maps. Maps never show names.</li>
        <li>To run your account: signing in, verifying your email, resetting your password and blocking lost cards.</li>
        <li>To protect the system: stopping password guessing and automated sign-ups, and keeping an audit log of administrator actions.</li>
        <li>To evaluate the system for our thesis: how well it works, how fast it is and how easy it is to use. Only totals and summaries appear in the thesis paper and presentations, <strong>never your name, ID number, card number or contact details</strong>. Our analytics page shows totals only and merges any group smaller than five people, so no one can be singled out.</li>
    </ul>
    <p>We process this data based on the consent you give at sign-up, and, in emergencies, to protect life and health. We do not sell your data, share it for advertising, or use it for anything beyond this pilot test and thesis.</p>
</section>

<section id="p-who">
    <h2>3. Who can see it</h2>
    <ul>
        <li><strong>You</strong> see your own profile, ID number and scan history.</li>
        <li><strong>The developers (thesis group)</strong> manage the system as administrators during the pilot.</li>
        <li><strong>Campus staff taking part in the pilot</strong> see only what their role needs: security staff work with gate scans and card reports, and DRRM staff see occupancy and roll calls. Staff access is limited by role and recorded in an audit log. Your accessibility or special assistance details are seen only by campus safety staff (Administrators, DRRM and Security), to help you.</li>
        <li><strong>Our thesis adviser and panel</strong> see only summarized results, not personal data.</li>
        <li>We share data with anyone else only when the law requires it, or with emergency responders when someone's life or safety is at risk.</li>
    </ul>
</section>

<section id="p-services">
    <h2>4. Services we use</h2>
    <p>These providers process data for us only to run the service:</p>
    <ul>
        <li><strong>Amazon Web Services (Lightsail, Singapore region)</strong> hosts the website and database.</li>
        <li><strong>Brevo</strong> delivers our emails and text messages (your email address or phone number and the message).</li>
        <li><strong>Cloudflare Turnstile</strong> checks that sign-ups and some sign-ins come from a person, not a bot. It sees technical details about your browser and network.</li>
    </ul>
    <p>Some of these providers store data outside the Philippines. We use them under their data protection terms.</p>
</section>

<section id="p-location">
    <h2>5. Your location</h2>
    <p>When you use "Route to safety" on the campus map, your browser may ask for your location. Your position is used <strong>only on your device</strong> to draw your route; it is not sent to or stored on our server. You can say no and still use the map, for example with a test point.</p>
    <p><strong>"Count me on campus" (phone app, on by default; you can turn it off).</strong> While it is on in the Campus Presence app, the app checks your location <strong>on your phone</strong> against the campus fence and tells our server whether you are <strong>inside or outside</strong> it (about once a minute while inside, and once when you leave). Your location itself is never sent. From app version 1.7 this is <strong>linked to your account</strong>: the server keeps only "inside" or "outside" and since when, and treats it like a gate scan, so you are counted correctly on or off campus even if you forget to scan in or out. Staff who can see who is on campus (as with gate scans) can see this too. These readings are deleted after two days, and all of them at once when you turn the setting off. When the phone notices you left without scanning out (or came in without scanning in), that is added to your scan history as an exit or entry marked "Last seen outside (phone)" or "Last seen inside (phone)", like a gate scan, and stays with your attendance records. From app version 1.10, while you are inside the fence it also sends which mapped campus building you are in and a rough area of campus (about 25 m), as described below, and Android's own geofence around campus wakes the app when you cross it, so this also works while the app is closed (that part needs location set to "Allow all the time"; without it, the app checks while it is running). Android shows a notification while it is on, and you can turn it off at any time in your profile.</p>
    <p><strong>When you open the phone app.</strong> Each time you open the Campus Presence app (at most once every two minutes), it checks your location once <strong>on your phone</strong> against the campus fence and tells our server only whether you are <strong>inside or outside</strong> it, never your location. This counts like a gate scan, so you are counted correctly even if you forgot to scan out (or in). While you are inside the campus fence it also sends <strong>which mapped campus building you are in</strong> (if any) and <strong>a rough area of campus, a square about 25 m wide</strong>, both worked out on your phone; never your exact location. Only the latest one is kept, it is used only for the occupancy heat maps (staff see how many people are in each building or area, not who is in which square), it stops counting after 30 minutes, and it is cleared when you leave campus or sign out of the app. It needs the app's location permission; if you don't allow location, only your gate scans count. These records are deleted after two days, and when you sign out of the app.</p>
</section>

<section id="p-retention">
    <h2>6. How long we keep it</h2>
    <ul>
        <li>Your data is kept only for the duration of the pilot test.</li>
        <li>Within <strong>30 days after the pilot ends</strong>, we delete all accounts, gate scans, sign-in records and backups. Only anonymous totals used in the thesis are kept.</li>
        <li>If you leave the pilot early, we delete your account and records when you ask.</li>
        <li>Verification codes expire after 10 minutes.</li>
    </ul>
</section>

<section id="p-security">
    <h2>7. How we protect it</h2>
    <p>The site uses HTTPS. Passwords and codes are stored hashed. Sign-in is protected by attempt limits and cooldowns, a captcha, and optional email codes. Staff access depends on role, and backups are encrypted with a password. No system is completely secure; if a breach affects your data, we will notify you and the National Privacy Commission as the law requires.</p>
</section>

<section id="p-rights">
    <h2>8. Your rights</h2>
    <p>Under the Data Privacy Act you may ask to be informed about, access, correct, or object to the processing of your data, ask for it to be erased or blocked where the law allows, get a copy in a portable format, and file a complaint with the National Privacy Commission (privacy.gov.ph). You can correct most details yourself in your profile. You may also withdraw from the pilot at any time without any effect on your grades or standing; just contact us and we will delete your data.</p>
</section>

<section id="p-contact">
    <h2>9. Contact the developers</h2>
    <p>For privacy questions, to see or correct your data, or to leave the pilot and have your data deleted, email the developers at <a href="mailto:projectmemu@gmail.com"><strong>projectmemu@gmail.com</strong></a>.</p>
</section>
