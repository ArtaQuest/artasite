<?php
namespace AQ;

/**
 * Mailer — every email ArtaQuest sends, in one place.
 *
 * One registry (TEMPLATES) of every outbound email, one branded HTML layout, one sender
 * identity: everything goes out as "ArtaQuest <support@artaquest.org>" (wp_mail_from is
 * forced globally, so stray WordPress-core notices use it too). Operators can reword any
 * subject/body at wp-admin → AQ Security → Emails; overrides live in the aq_email_templates
 * option (copy only — never secrets; the DB is public).
 *
 * Delivery: by default mail rides the host's relay (WP.com Atomic) with the forced From.
 * When MAIL_SMTP_PASSWORD (+ optionally MAIL_SMTP_HOST/PORT/USER) is present via Secrets::get — i.e. set
 * in the AQ Security vault — phpmailer switches to authenticated SMTP as support@artaquest.org,
 * which keeps strict SPF/DKIM/DMARC happy. Timeout is bounded; a mail failure never blocks
 * the caller (wp_mail returns false, callers already treat email as best-effort).
 *
 * Templates are plain text with {{var}} placeholders; the renderer escapes everything,
 * auto-links URLs, renders the optional 'big' var as a large gold chip (the sign-in code)
 * and the optional 'cta' as a blue button. Test seam: filter aq_mail_send (return non-null
 * to swallow the send).
 */
class Mailer {

	const FROM_EMAIL = 'support@artaquest.org';
	const FROM_NAME  = 'ArtaQuest';
	const OPTION     = 'aq_email_templates'; // [key => ['subject'=>…, 'body'=>…]] overrides

	/**
	 * Every email the platform can send. 'audience' is who receives it; 'vars' documents the
	 * placeholders a template may use (plus the auto vars {{site_url}} and {{security_url}});
	 * 'big' names a var rendered as a large gold chip; 'cta' is [label, url-template] rendered
	 * as a blue button ('/path' resolves against home_url); 'sample' feeds the admin test-send.
	 */
	const TEMPLATES = [
		// The daily statement. It moves no money — every line was charged the moment it happened, which
		// is what pay-per-use means — so this exists to make an after-the-fact charge checkable: what
		// ran, for how long, and what each piece cost, itemised.
		'usage_invoice' => [
			'label'     => 'Daily usage invoice',
			'audience'  => 'member',
			'subject'   => 'Your ArtaQuest day: {{total}} ArtaCoin',
			'body'      => "Hello {{name}},\n\nHere is your work on ArtaQuest on {{day}} — {{items}} item(s), about \${{usd}}.\n\n{{summary}}\n\n{{table}}\nYou are charged only for what actually ran, from the compute it really used and the gold price at the time. Nothing is estimated or held in advance.\n\nOne ArtaCoin is one milligram of gold, and gold does not come in fractions of a milligram — so usage adds up exactly, only whole coins are taken, and the remaining {{carry}} is carried to tomorrow rather than rounded away.\n\nIf a charge looks wrong, reply to this email and we will look at it with you.",
			// Two code-built blocks: the three figures that matter, and the day itself as a table. Both
			// are assembled in Usage.php from escaped values — never from anything a member typed.
			'html_vars' => [ 'summary', 'table' ],
			'cta'       => [ 'See every charge', '/user-account/' ],
			'vars'      => [ 'name', 'day', 'summary', 'table', 'items', 'total', 'usd', 'charged', 'carry' ],
			'sample'    => [
				'name' => 'Arash', 'day' => 'Sunday 9 August', 'items' => '3', 'total' => '10.6515', 'usd' => '1.49',
				'charged' => '10', 'carry' => '0.6515',
				'summary' => '<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="margin:2px 0 18px"><tr><td width="33%" style="padding:0 6px 0 0"><div style="background:#f6f8fb;border-radius:10px;padding:12px 14px"><div style="font-size:20px;font-weight:700;color:#42A6FF">10.6515 &#8371;</div><div style="font-size:12px;color:#8a97a6;margin-top:2px">used today</div></div></td><td width="33%" style="padding:0 6px 0 0"><div style="background:#f6f8fb;border-radius:10px;padding:12px 14px"><div style="font-size:20px;font-weight:700;color:#1f2a37">10 &#8371;</div><div style="font-size:12px;color:#8a97a6;margin-top:2px">charged, in whole coins</div></div></td><td width="33%"><div style="background:#f6f8fb;border-radius:10px;padding:12px 14px"><div style="font-size:20px;font-weight:700;color:#1f2a37">99.00 &#8371;</div><div style="font-size:12px;color:#8a97a6;margin-top:2px">balance now</div></div></td></tr></table>',
				'table'   => '<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="margin:0 0 18px;border-collapse:collapse"><tr><th style="padding:0 8px 6px 0;font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:.04em;color:#8a97a6;text-align:left">What you asked</th><th style="padding:0 8px 6px 0;font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:.04em;color:#8a97a6;text-align:left">Mode</th><th style="padding:0 8px 6px 0;font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:.04em;color:#8a97a6;text-align:right">Time</th><th style="padding:0 8px 6px 0;font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:.04em;color:#8a97a6;text-align:right">Cost</th></tr><tr><td style="padding:9px 8px 9px 0;border-top:1px solid #eef2f7;font-size:13px;color:#1f2a37">Plot y=sin(x) for x in 0..4pi and show me the picture</td><td style="padding:9px 8px 9px 0;border-top:1px solid #eef2f7;font-size:13px;color:#8a97a6">Deep</td><td style="padding:9px 8px 9px 0;border-top:1px solid #eef2f7;font-size:13px;color:#8a97a6;text-align:right">47s</td><td style="padding:9px 8px 9px 0;border-top:1px solid #eef2f7;font-size:13px;font-weight:600;text-align:right">3.2317 &#8371;</td></tr><tr><td style="padding:9px 8px 9px 0;border-top:1px solid #eef2f7;font-size:13px;color:#1f2a37">Terminal session</td><td style="padding:9px 8px 9px 0;border-top:1px solid #eef2f7;font-size:13px;color:#8a97a6">Thoughtful</td><td style="padding:9px 8px 9px 0;border-top:1px solid #eef2f7;font-size:13px;color:#8a97a6;text-align:right">10m 12s</td><td style="padding:9px 8px 9px 0;border-top:1px solid #eef2f7;font-size:13px;font-weight:600;text-align:right">0.5265 &#8371;</td></tr></table>',
			],
		],
		'signin_code' => [
			'label'    => 'Sign-in code',
			'audience' => 'member',
			'subject'  => 'Your ArtaQuest sign-in code',
			'body'     => "Here is your sign-in code:\n\n{{code}}\n\nIt expires in 10 minutes. If you didn't request it, you can safely ignore this email — no one can sign in without it.",
			'big'      => 'code',
			'vars'     => [ 'code' ],
			'sample'   => [ 'code' => '123456' ],
		],
		'signin_locked' => [
			'label'    => 'Sign-in temporarily locked',
			'audience' => 'member',
			'subject'  => 'Sign-in to your ArtaQuest account is paused',
			'body'     => "We saw repeated failed code attempts on your account, so we paused sign-in for about {{minutes}} minutes to protect it.\n\nIf this was you, just wait and try again. If not, your account is still safe — no one can sign in without a code sent to this inbox.",
			'vars'     => [ 'minutes' ],
			'sample'   => [ 'minutes' => '60' ],
		],
		/**
		 * A direct message arrived while the member was away. It deliberately carries NO message
		 * text: an email is copied, forwarded and stored by other parties, so the text stays in Chat.
		 * (ArtaChat messages are not encrypted — the server can read them — so this is a choice, not
		 * a limit, and the email says so.)
		 */
		'dm_received' => [
			'label'    => 'New direct message',
			'audience' => 'member',
			'subject'  => '{{sender}} sent you a message on ArtaQuest',
			'body'     => "{{sender}} sent you a message, and it's still unread.\n\nWe don't put message text in email — open Chat to read it. (ArtaChat messages are not encrypted: ArtaQuest is radically transparent, and the server can read them.)\n\nWe only email you when a message has been sitting unread for a few minutes while you're away — read it first and this never arrives — and at most once every 30 minutes per conversation. To stop these, turn off \"Email me when a message arrives\" in Chat.",
			'cta'      => [ 'Open Chat', '/messages/' ],
			'vars'     => [ 'sender' ],
			'sample'   => [ 'sender' => 'Arash' ],
		],
		/**
		 * Somebody you don't know has asked to message you. Deliberately a SEPARATE template from
		 * dm_received: a request is a decision to make, not a message to read, and it is the only
		 * email a member can receive from an account they have no relationship with — so it says so
		 * plainly, and says what happens if they do nothing (nothing).
		 */
		'dm_request' => [
			'label'    => 'Message request from a member you don’t follow',
			'audience' => 'member',
			'subject'  => '{{sender}} would like to message you',
			'body'     => "{{sender}} sent you a message request on ArtaQuest.\n\nThey can't reach your inbox until you accept: a request holds at most three messages and then waits. Accept it and the conversation becomes an ordinary one; decline and they can't write again. Doing nothing is also an answer — the request simply stays where it is.\n\nWe don't put message text in email — open Chat to see what they wrote. (ArtaChat messages are not encrypted: ArtaQuest is radically transparent, and the server can read them.)\n\nThis is the only email a member you don't follow can cause: one per request. To stop them, turn off \"Email me when a message arrives\" in Chat.",
			'cta'      => [ 'See the request', '/messages/?box=requests' ],
			'vars'     => [ 'sender' ],
			'sample'   => [ 'sender' => 'Arash' ],
		],
		'new_device' => [
			'label'    => 'New device signed in',
			'audience' => 'member',
			'subject'  => 'New sign-in to your ArtaQuest account',
			'body'     => "A new sign-in to your account from {{where}} on {{device}}.\n\nWhen: {{when}}\nIP: {{ip}}\n\nIf this was you, no action is needed. If not, open Account → Security, sign out that device, then request a fresh sign-in code.",
			'cta'      => [ 'Review your sessions', '/user-account/' ],
			'vars'     => [ 'where', 'device', 'when', 'ip' ],
			'sample'   => [ 'where' => 'London, GB', 'device' => 'Safari on macOS', 'when' => 'Jun 11, 2026 · 14:05', 'ip' => '203.0.113.7' ],
		],
		/*
		 * ── Meetings ──
		 * A meeting is a PROMISE between two people, and until now the only place it was ever
		 * announced was the bell inside the site: someone could take an hour of your week and you
		 * would not know unless you happened to visit. These four are the letters that go with the
		 * bells, and they share the bell's `ref`, so each is sent exactly once (see Notify::push_mail).
		 *
		 * NONE OF THEM QUOTES THE AGENDA. The booking page invites a visitor — often a stranger — to
		 * write what they would like to talk about, and copying that sentence into somebody's mail
		 * provider spreads it into a system neither party chose. The email says a note exists and
		 * links to the meeting, where it is read once, in one place. That also keeps this templated
		 * copy true after the agenda is sealed and the server can no longer read it at all.
		 *
		 * Times are always given in the MEETING's own zone and the zone is NAMED (Meetings::when_line),
		 * because the one thing an email cannot know is what o'clock it is where the reader is sitting.
		 */
		'meet_booked' => [
			'label'    => 'Somebody booked one of your published hours',
			'audience' => 'member',
			'subject'  => '{{who}} booked you — {{when_short}}',
			'body'     => "{{who}} took one of the hours you publish on your booking page, so it is now an ordinary meeting in your calendar.\n\nWhat: {{title}}\nWhen: {{when}}\n\n{{note_line}}You do not need to reply or confirm anything — you offered the time and they took it. If it no longer suits, open the meeting and cancel it; they are told straight away.\n\nTo stop these emails, turn off \"Email me about my meetings\" on the Meet page. The bell inside ArtaQuest keeps working either way.",
			'cta'      => [ 'Open the meeting', '{{meet_url}}' ],
			'vars'     => [ 'who', 'title', 'when', 'when_short', 'note_line', 'meet_url' ],
			'sample'   => [
				'who' => 'Cara', 'title' => 'A chat with Arash', 'when' => 'Thu 20 Aug, 14:00 Europe/Istanbul (the meeting’s own timezone). The room opens 15 minutes before it starts.',
				'when_short' => 'Thu 20 Aug, 14:00', 'note_line' => "They left a note about what they would like to talk about. It is on the meeting page.\n\n",
				'meet_url' => '/meet/1',
			],
		],
		'meet_confirmed' => [
			'label'    => 'Your booking is confirmed',
			'audience' => 'member',
			'subject'  => 'Booked: {{when_short}} with {{host}}',
			'body'     => "That is arranged. It is an ordinary meeting now — in your calendar and in {{host}}'s.\n\nWhat: {{title}}\nWhen: {{when}}\nWith: {{host}}\n\nThe call happens on ArtaMeet, in your browser, and it is encrypted end to end — there is no bridge in the middle holding your video. Nobody has to write back to make this happen; the time is yours.\n\nIf the time no longer works you have two ways out, both on the meeting page: ask {{host}} for a different time, or cancel — which puts the hour straight back on offer for somebody else. Either way {{host}} is told.",
			'cta'      => [ 'Open the meeting', '{{meet_url}}' ],
			'vars'     => [ 'title', 'host', 'when', 'when_short', 'meet_url' ],
			'sample'   => [
				'title' => 'A chat with Arash', 'host' => 'Arash', 'when_short' => 'Thu 20 Aug, 14:00', 'meet_url' => '/meet/1',
				'when' => 'Thu 20 Aug, 14:00 Europe/Istanbul (the meeting’s own timezone). The room opens 15 minutes before it starts.',
			],
		],
		'meet_reminder' => [
			'label'    => 'A meeting is about to start',
			'audience' => 'member',
			'subject'  => '{{head}}',
			'body'     => "{{body}}\n\nYou can arrive early and check your camera without anybody watching.\n\nTo stop these, turn off \"Email me about my meetings\" on the Meet page.",
			'cta'      => [ 'Open the meeting', '{{meet_url}}' ],
			'vars'     => [ 'head', 'body', 'meet_url' ],
			'sample'   => [ 'head' => 'Starting soon: A chat with Arash', 'body' => 'Starts in 30 minutes — Thu 20 Aug, 14:00 Europe/Istanbul (the meeting’s own timezone).', 'meet_url' => '/meet/1' ],
		],
		'meet_retime' => [
			'label'   => 'Meeting — somebody asked to move it',
			'subject' => '{{who}} asked to move {{title}}',
			'vars'    => [ 'who', 'title', 'when', 'was', 'meet_url' ],
			'sample'  => [ 'who' => 'Cara', 'title' => 'A chat with Arash', 'was' => 'Thursday 14 August at 2:00 pm',
			               'when' => 'Friday 15 August at 4:00 pm', 'meet_url' => '/meet/12' ],
			'cta'     => [ 'Answer them', '{{site_url}}{{meet_url}}' ],
			'body'    => "{{who}} can't make {{title}} and has asked for a different time.\n\n"
			           . "It is currently {{was}}.\nThey have suggested {{when}}.\n\n"
			           . "Nothing has moved: the meeting keeps its time, and your calendar keeps its entry, until you say yes.\n\n"
			           . "To stop these emails, turn off \"Email me about meetings\" on the Meet page.",
		],
		'meet_changed' => [
			'label'    => 'A meeting was moved or called off',
			'audience' => 'member',
			'subject'  => '{{head}}',
			'body'     => "{{head}}.\n\n{{when}}\n\nNothing is expected of you — this is the notice, not a question. Open the meeting to see where it stands.\n\nTo stop these, turn off \"Email me about my meetings\" on the Meet page.",
			'cta'      => [ 'Open the meeting', '{{meet_url}}' ],
			'vars'     => [ 'head', 'when', 'meet_url' ],
			'sample'   => [ 'head' => 'A chat with Arash was cancelled', 'when' => 'It was going to be Thu 20 Aug, 14:00 Europe/Istanbul.', 'meet_url' => '/meet/1' ],
		],
		/* ArtaCast — the partner's single-use link. The address was typed by their spouse, who may be
		 * the only one of the two with an account, so the letter explains the show and says plainly
		 * that nothing happens unless they click. The requester's name is attacker-controlled by
		 * construction (anybody may ask), so it arrives through Mailer::safe_var. */
		'cast_invite' => [
			'label'    => 'ArtaCast — your partner asked you both onto the show',
			'audience' => 'anyone',
			'subject'  => '{{who}} would like you both on ArtaCast',
			'body'     => "Hello {{partner}},\n\n{{who}} has asked to appear on ArtaCast — the ArtaQuest show where the host talks with couples about how they stayed together — and named you as the other half.\n\nOpen the link below to join them. You will be asked to sign in (or to create a free account in one step), then you can check the few details {{who}} entered about you, add a photograph, and see the episode frame the two of you will appear in. Once a recording time is chosen you are seated in it automatically — it is an encrypted ArtaMeet video call with the host.\n\nThe link works once and expires in 14 days. If you don't know {{who}}, ignore this email — nothing happens unless you click.",
			'cta'      => [ 'Join them on ArtaCast', '{{url}}' ],
			'vars'     => [ 'who', 'partner', 'url' ],
			'sample'   => [ 'who' => 'Arash', 'partner' => 'Ana', 'url' => '/artacast/?invite=example' ],
		],
		'cdn_quota' => [
			'label'    => 'Media CDN approaching its free tier',
			'audience' => 'operator',
			'subject'  => '⚠️ [ArtaQuest CDN] {{metric}} at {{percent}}% of the free tier',
			'body'     => "{{body}}\n\nThis is a WARNING, not an outage — nothing has stopped working. You are being told at 90% so there is time to act before anything is billed.\n\n— ArtaQuest media monitor on {{site_url}}",
			'cta'      => [ 'Open AQ Security', '{{security_url}}' ],
			'vars'     => [ 'metric', 'percent', 'body' ],
			'sample'   => [ 'metric' => 'Storage', 'percent' => '91.4', 'body' => 'Storage on the media CDN has reached 91.4% of the free tier.' ],
		],
		// ArtaCast: the live relay failed its pre-show checks twice (before and after an automatic
		// restart). To the episode's host and the operator. Every value is code-built (CastRelay::alert).
		'cast_relay_alert' => [
			'label'    => 'ArtaCast — the live relay is not ready before an episode',
			'audience' => 'operator',
			'subject'  => '⚠️ [ArtaCast] {{head}}',
			'body'     => "{{body}}\n\n— ArtaCast relay scheduler on {{site_url}}",
			'cta'      => [ 'Open ArtaCast Live', '/wp-admin/admin.php?page=aq-cast-live#relay' ],
			'vars'     => [ 'head', 'body' ],
			'sample'   => [ 'head' => 'The ArtaCast live relay is not ready', 'body' => "The ArtaCast live relay did not pass its pre-show checks, even after an automatic restart.\n\nWhat failed:\nEncode self-test (1080p30 → local RTMP): 201/240 frames · the encode fell behind real time" ],
		],
		'security_alert' => [
			'label'    => 'Security watchdog alarm',
			'audience' => 'operator',
			'subject'  => '{{tag}} {{subject}}',
			'body'     => "{{body}}\n\nIf this was you, no action is needed — baselines update automatically.\n\n— ArtaQuest Watchdog on {{site_url}}",
			'cta'      => [ 'Review in AQ Security', '{{security_url}}' ],
			'vars'     => [ 'tag', 'subject', 'body' ],
			'sample'   => [ 'tag' => '⚠️ [ArtaQuest security]', 'subject' => 'Sample alarm', 'body' => 'This is what a real watchdog alarm will look like.' ],
		],
		'security_test' => [
			'label'    => 'Security test alert',
			'audience' => 'operator',
			'subject'  => '✅ [ArtaQuest security] Test alert — channel works',
			'body'     => "This is a TEST alert from the ArtaQuest security watchdog, triggered manually by {{by}} from wp-admin → AQ Security.\n\nIf you received this email AND see a notification on your bell, the alarm channel works — real tamper/trap/rotation alarms will reach you the same way. No action needed.\n\n— ArtaQuest Watchdog on {{site_url}}",
			'vars'     => [ 'by' ],
			'sample'   => [ 'by' => 'an operator' ],
		],
		'ticket_stuck' => [
			'label'    => 'Ticket is proving hard (autopilot)',
			'audience' => 'operator',
			'subject'  => 'ArtaQuest: ticket #{{id}} is proving hard ({{attempts}} attempts)',
			'body'     => "The autopilot has tried ticket #{{id}} (“{{title}}”) {{attempts}} times without shipping — it may want a human eye. It will keep retrying with backoff.",
			'cta'      => [ 'Open the ticket', '{{url}}' ],
			'vars'     => [ 'id', 'title', 'attempts', 'url' ],
			'sample'   => [ 'id' => '42', 'title' => 'Example ticket', 'attempts' => '5', 'url' => '/issues/?ticket=42' ],
		],
		'ticket_approval' => [
			'label'    => 'Major change needs approval (autopilot)',
			'audience' => 'operator',
			'subject'  => 'ArtaQuest: approve a major change? (ticket #{{id}})',
			'body'     => "Arta’s autonomous developer wants to ship a fix for a {{kind}} ticket, but judged it needs a MAJOR architectural change — so it’s holding for your OK.\n\nTicket #{{id}}: {{title}}\n\nProposed approach:\n{{plan}}\n\n▶ Approve (it will build + deploy this automatically):\n{{approve_url}}\n\n✕ Decline (it will stop and leave this for a human):\n{{decline_url}}\n\nFull thread: {{url}}",
			'vars'     => [ 'id', 'title', 'kind', 'plan', 'approve_url', 'decline_url', 'url' ],
			'sample'   => [ 'id' => '42', 'title' => 'Example ticket', 'kind' => 'feature', 'plan' => 'A sample plan.', 'approve_url' => '/', 'decline_url' => '/', 'url' => '/issues/?ticket=42' ],
		],
		// The gate is the SUBMITTING MEMBER's inbox: author_id is that member, and the secret goes to the
		// address they registered with. Until 2026-08-04 nothing linked that account to a Kaggle handle,
		// so "the author IS the publisher" claimed a binding the code could not make; since then a member
		// may only submit a notebook from a Kaggle account they have PROVED they control (KaggleId), and
		// Kernel::inspect blocks on it. The wording below DATES that rule and asks the reader to check
		// this one work against it, rather than asserting the proof per-send: a draft checked before that
		// date keeps its frozen report, so not every recipient of this email has been held to the rule —
		// and the template has no var that could tell them apart.
		//
		// "cleared every check that can block publication", not "every reproducibility check": warnings
		// do not block (Kernel::report only counts BLOCK failures and pending), and checks_html prints
		// every non-passing item underneath — so a mail promising a clean sheet would be contradicted a
		// paragraph later by the very list it introduces.
		'nb_confirm' => [
			'label'     => 'Publish your work? (only you can, from your own inbox)',
			'audience'  => 'member',
			'subject'   => 'Confirm to publish? — {{title}}',
			'body'      => "The work you submitted, “{{title}}”, cleared every check that can block publication. Warnings never block — any that this work carries are listed below, and they publish with it. One question remains, and it is yours alone:\n\nDo you want to publish it?\n\nConfirming publishes it IMMEDIATELY: the work is listed publicly, its files enter the Library, and a PERMANENT DOI mints — crediting the notebook's Kaggle author, with your ArtaQuest name recorded on it as contributor. Since 4 August 2026 we accept a notebook only from a Kaggle account its submitter has proved they control, so that author should be you: check that the Kaggle link below is your own account, and if it is not, withdraw instead. A DOI is forever and cannot be quietly undone, so look it over first. Nothing publishes until you confirm here, whoever (or whatever) requested it — not even an app or AI agent using your own API token.\n\nWhat we checked, read back from Kaggle:\n\n{{checks_html}}\n\nThe notebook on Kaggle:\n{{kernel}}\n\nRead the draft (the work page):\n{{draft}}\n\nThe button opens a review page that embeds your working deliverable and shows exactly what publishing means (nothing happens on the click itself). Publish there, or withdraw and the work stays a private draft. The link is single-use and bound to this exact version; any edit on Kaggle voids it. If you did not request publication, simply do nothing — or withdraw.",
			'cta'       => [ 'Review & publish (mints the DOI)', '{{url}}' ],
			'vars'      => [ 'id', 'title', 'kind', 'checks_html', 'kernel', 'url', 'draft' ],
			'html_vars' => [ 'checks_html' ],
			'sample'    => [ 'id' => '7', 'title' => 'Example work', 'kind' => 'dataset', 'checks_html' => '<div style="font-size:13px">18 reproducibility checks passed</div>', 'kernel' => 'https://www.kaggle.com/code/you/your-notebook', 'url' => '/', 'draft' => '/nb/7/example-work/' ],
		],
		'news_confirm' => [
			'label'    => 'ArtaNews reports awaiting your decision (nothing publishes automatically)',
			'audience' => 'member',
			'subject'  => '{{count}} ArtaNews report(s) awaiting your decision',
			'body'     => "The instruments detected something and ArtaNews has written up what they measured. Nothing has been published.\n\nEvery report below is a private draft until you say otherwise. Each link is single-use and belongs to that one report, so confirming one says nothing about the others — and opening a link only shows you the measurements; it publishes nothing on the click.\n\nThese pages state what an instrument recorded and what it cannot establish. They never assert a cause or name anyone, because a satellite sees radiant heat and a seismometer sees ground motion — nothing more.\n\n{{items}}\n\nIf you do nothing, nothing is published.",
			'vars'     => [ 'count', 'items' ],
			'sample'   => [ 'count' => '2', 'items' => "• Major heat signature, Kakhovka Ukraine (316 MW)\n  A signature classified as a high-intensity thermal anomaly was measured near Kakhovka, Ukraine.\n  Review & publish: https://artaquest.com/wp-admin/admin-post.php?action=aq_news_confirm&slug=example&k=deadbeef" ],
		],
		/* ArtaCast — the finishing run on Kaggle produced the release file. The letter deliberately
		 * carries no download link: Kaggle's URLs are signed and short-lived, so they are minted when
		 * the host opens their show page. */
		'cast_ready' => [
			'label'    => 'ArtaCast — a guest application is ready for the host to confirm',
			'audience' => 'member',
			'subject'  => 'ArtaCast: {{names}} is waiting for your word',
			'body'     => "{{names}} has completed their ArtaCast application — portrait, department, honour standing, topic and a short bio — and is waiting for you.\n\nOpen your show, read the application, and confirm the interview. They can pick a time in your calendar the moment you do; declining tells them plainly and closes the application.",
			'cta'      => [ 'Open your show', '/artacast/' ],
			'vars'     => [ 'names' ],
			'sample'   => [ 'names' => 'Ayşe Yılmaz' ],
		],
		'cast_confirmed' => [
			'label'    => 'ArtaCast — the host confirmed the episode',
			'audience' => 'member',
			'subject'  => '{{host}} confirmed your ArtaCast episode',
			'body'     => "{{host}} has read your application and confirmed your ArtaCast interview ({{names}}).\n\nThe next step is yours: open the show page and pick a time — any free slot in {{host}}’s calendar. It becomes an encrypted ArtaMeet video call in both your calendars, and the interview is announced as a live stream on the ArtaFather YouTube channel, with a room where the audience sends questions.",
			'cta'      => [ 'Pick a time', '/artacast/' ],
			'vars'     => [ 'host', 'names' ],
			'sample'   => [ 'host' => 'Arash', 'names' => 'Ayşe Yılmaz' ],
		],
		'cast_declined' => [
			'label'    => 'ArtaCast — the host could not take the episode',
			'audience' => 'member',
			'subject'  => 'About your ArtaCast application',
			'body'     => "{{host}} read your application ({{names}}) and, this time, could not take the interview.{{note_line}}\n\nNothing else changes on your account, and any time you had booked has been released. You are welcome to apply again from the show page.",
			'cta'      => [ 'Open ArtaCast', '/artacast/' ],
			'vars'     => [ 'host', 'names', 'note_line' ],
			'sample'   => [ 'host' => 'Arash', 'names' => 'Ayşe Yılmaz', 'note_line' => '' ],
		],
		'rec_final' => [
			'label'    => 'A meeting recording is finished',
			'audience' => 'member',
			'subject'  => 'Your recording of “{{title}}” is ready',
			'body'     => "The recording of {{title}} has been finished: the voices were cleaned with {{model}}, the loudness set to YouTube's target, and the picture left exactly as it was recorded.\n\nOpen the meeting to download the final file and the report — the links are made fresh each time the page is opened.",
			'cta'      => [ 'Open the meeting', '{{meet_url}}' ],
			'vars'     => [ 'title', 'model', 'meet_url' ],
			'sample'   => [ 'title' => 'A chat with Arash', 'model' => 'MossFormer2_SE_48K', 'meet_url' => '/meet/1' ],
		],
		'cast_final' => [
			'label'    => 'ArtaCast — the episode is finished',
			'audience' => 'member',
			'subject'  => 'Your ArtaCast episode with {{names}} is ready',
			'body'     => "The recording with {{names}} has been finished: the voices were cleaned with {{model}}, the loudness set to YouTube's target, and the picture left exactly as you recorded it.\n\nOpen your show to download the final file, the thumbnail and the report — the links are made fresh each time the page is opened. Upload the file to YouTube as it is.",
			'cta'      => [ 'Open your show', '/artacast/' ],
			'vars'     => [ 'names', 'model' ],
			'sample'   => [ 'names' => 'Ayşe Yılmaz', 'model' => 'MossFormer2_SE_48K' ],
		],
		'passkey_added' => [
			'label'    => 'A passkey was added (publication co-signing key)',
			'audience' => 'member',
			'subject'  => 'A new passkey was added to your ArtaQuest account',
			'body'     => "A passkey (\"{{label}}\") was just enrolled on your account. From now on it co-signs your publications: publishing asks this device to cryptographically sign the exact work being published, and that signature becomes part of the public record.\n\nIf you added it, no action is needed. If you did NOT, someone with access to your session enrolled a signing key — revoke it immediately in Settings and sign out other devices.",
			'cta'      => [ 'Review your passkeys', '/user-account/' ],
			'vars'     => [ 'label' ],
			'sample'   => [ 'label' => 'MacBook Touch ID' ],
		],
		'passkey_revoked' => [
			'label'    => 'A passkey was revoked (publication signing key)',
			'audience' => 'member',
			'subject'  => 'A passkey was revoked from your ArtaQuest account',
			'body'     => "The passkey \"{{label}}\" was just revoked from your account and can no longer sign your publications.\n\nIf you revoked it, no action is needed. If you did NOT, someone with access to your session (or your account) removed a signing key — this can be a prelude to publishing in your name. Sign out other devices immediately and add a fresh passkey.",
			'cta'      => [ 'Review your passkeys', '/user-account/' ],
			'vars'     => [ 'label' ],
			'sample'   => [ 'label' => 'MacBook Touch ID' ],
		],
		'nb_integrity' => [
			'label'    => 'SECURITY: work published without the author\'s verified confirmation',
			'audience' => 'operator',
			'subject'  => 'ArtaQuest SECURITY: unauthorised publication reverted (nb {{ids}})',
			'body'     => "The integrity watchdog found published work(s) with NO matching author-confirmation record — meaning something flipped them live without the emailed approval of the member who brought them here.\n\nReverted to draft: notebook(s) {{ids}}.\n\nNo action is needed to contain it (the demotion already happened and they are no longer publicly listed), but this indicates something on the server attempted to bypass the publication gate — worth investigating how.",
			'vars'     => [ 'ids' ],
			'sample'   => [ 'ids' => '45' ],
		],
		'delete_account' => [
			'label'    => 'Account deletion code',
			'audience' => 'member',
			'subject'  => 'Confirm deleting your ArtaQuest account',
			'body'     => "Use this code to permanently delete your ArtaQuest account:\n\n{{code}}\n\nIt expires in 15 minutes. Deleting your account erases your profile, posts and progress for good — it can't be undone. If you didn't request this, you can safely ignore this email and your account stays exactly as it is.",
			'big'      => 'code',
			'vars'     => [ 'code' ],
			'sample'   => [ 'code' => '123456' ],
		],
		'ticket_shipped' => [
			'label'    => 'Your contribution is live',
			'audience' => 'member',
			'subject'  => 'Your ArtaQuest contribution is live',
			'body'     => "Good news — Arta has shipped a fix for the ticket you raised:\n\n“{{title}}”\n\nIt’s live on ArtaQuest now. Take a look and, if you’re happy, mark it resolved.\n\nThank you for making ArtaQuest better.",
			'cta'      => [ 'Review your ticket', '{{url}}' ],
			'vars'     => [ 'title', 'url' ],
			'sample'   => [ 'title' => 'Example ticket', 'url' => '/issues/?ticket=42' ],
		],
		// ── ArtaShop (hard copies shipped worldwide with PTT — Turkish Post) ──
		'shop_order' => [
			'label'    => 'Shop order confirmation + invoice',
			'audience' => 'member',
			'subject'  => 'Order #{{id}} confirmed — your ArtaQuest invoice',
			'body'     => "Thank you — your order is confirmed and paid from your wallet. This email is your invoice.\n\nINVOICE — ArtaQuest Foundation\nOrder #{{id}} · {{date}}\n\n{{items}}\n\nGoods: ₳{{goods}}\nShipping ({{service}}): ₳{{shipping}}\n{{fee_detail}}\nTotal paid: ₳{{total}}\n\nDeliver to:\n{{address}}\n\n{{service_note}} We’ll email you again the moment it ships.",
			'cta'      => [ 'View your orders', '/shop/' ],
			'vars'     => [ 'id', 'date', 'items', 'goods', 'shipping', 'service', 'fee_detail', 'total', 'address', 'service_note' ],
			'sample'   => [ 'id' => '1', 'date' => 'Jul 4, 2026', 'items' => '1× ArtaQuest mug — ₳85', 'goods' => '85', 'shipping' => '77', 'service' => 'registered & tracked', 'fee_detail' => 'Shipping is the exact fee our postal carrier charges us for postage and customs clearance — passed through at cost, nothing added.', 'total' => '162', 'address' => "Test Person\nMusterstrasse 12\n10115 Berlin, DE", 'service_note' => 'Your parcel travels registered and gets a tracking number.' ],
		],
		'shop_shipped' => [
			'label'    => 'Shop order shipped (tracking)',
			'audience' => 'member',
			'subject'  => 'Order #{{id}} is on its way',
			'body'     => "Your order has been handed to our postal carrier and is on its way to you.\n\n{{items}}\n\n{{track_line}}\n\n{{tracking}}",
			'big'      => 'tracking',
			'cta'      => [ 'Track your parcel', '{{track_url}}' ],
			'vars'     => [ 'id', 'items', 'tracking', 'track_line', 'track_url' ],
			'sample'   => [ 'id' => '1', 'items' => '1× ArtaQuest mug — ₳85', 'tracking' => 'RR123456789TR', 'track_line' => 'Your tracking number (follow it door-to-door at the button below — it also works on your national post’s tracker once the parcel enters your country):', 'track_url' => 'https://gonderitakip.ptt.gov.tr/Track/Verify?q=RR123456789TR' ],
		],
		'shop_refund' => [
			'label'    => 'Shop order cancelled + refunded',
			'audience' => 'member',
			'subject'  => 'Order #{{id}} cancelled — ₳{{total}} refunded',
			'body'     => "Your order #{{id}} was cancelled before shipping and the full ₳{{total}} is back in your wallet.\n\n{{items}}\n\nIf you didn’t expect this, just reply to this email and we’ll sort it out.",
			'cta'      => [ 'See your wallet', '/wallet/' ],
			'vars'     => [ 'id', 'total', 'items' ],
			'sample'   => [ 'id' => '1', 'total' => '162', 'items' => '1× ArtaQuest mug — ₳85' ],
		],
	];

	// ── Boot (called from Watchdog::boot at plugins_loaded) ──────────────────

	public static function boot() {
		// ONE sender identity for everything wp_mail sends, including WordPress-core notices.
		add_filter( 'wp_mail_from', fn() => self::FROM_EMAIL );
		add_filter( 'wp_mail_from_name', fn() => self::FROM_NAME );
		// Authenticated SMTP as support@ when credentials exist in the AQ Security vault.
		add_action( 'phpmailer_init', [ self::class, 'smtp' ] );
		add_action( 'admin_menu', [ self::class, 'admin_menu' ], 60 ); // after the AQ Security parent
		add_action( 'admin_init', [ self::class, 'handle_actions' ] );
	}

	/** @param \PHPMailer\PHPMailer\PHPMailer $m */
	public static function smtp( $m ) {
		$pass = Secrets::get( 'MAIL_SMTP_PASSWORD' );
		if ( $pass === '' ) { return; } // no creds → host relay with the forced From
		$m->isSMTP();
		$m->Host       = Secrets::get( 'MAIL_SMTP_HOST' ) ?: 'smtp.gmail.com';
		$m->Port       = (int) ( Secrets::get( 'MAIL_SMTP_PORT' ) ?: 587 );
		$m->SMTPAuth   = true;
		$m->Username   = Secrets::get( 'MAIL_SMTP_USER' ) ?: self::FROM_EMAIL;
		$m->Password   = $pass;
		$m->SMTPSecure = $m->Port === 465 ? 'ssl' : 'tls';
		$m->Timeout    = 10; // bounded — a dead relay must never hang a request
	}

	// ── Sending ──────────────────────────────────────────────────────────────

	/** Operator alert address — vault/env MAIL_ALERTS_TO, else the site admin email. */
	public static function operator() {
		return Secrets::get( 'MAIL_ALERTS_TO' ) ?: get_option( 'admin_email' );
	}

	/** Send one templated email. Returns wp_mail's bool; unknown keys are a no-op (false). */
	public static function send( $key, $to, $vars = [] ) {
		$tpl = self::template( $key );
		if ( ! $tpl || ! is_email( $to ) ) { return false; }
		$subject = self::fill( $tpl['subject'], $vars );
		$html    = self::layout( self::body_html( $tpl, $vars ) );
		// Test seam — but NEVER for the publication-confirm template on a live site: its vars
		// carry the single-use publish secret, and a filter added via `wp eval` could capture
		// it (the exact bypass class of the nb45 incident). Local dev opts in by defining
		// AQ_MAIL_SEAM in wp-config.php (gitignored); production never defines it.
		if ( $key !== 'nb_confirm' || ( defined( 'AQ_MAIL_SEAM' ) && AQ_MAIL_SEAM ) ) {
			$pre = apply_filters( 'aq_mail_send', null, $key, $to, $subject, $vars ); // test seam
			if ( $pre !== null ) { return (bool) $pre; }
		}
		// NEVER TO A RESERVED DOMAIN. RFC 2606 / 6761 names (.test, .example, .invalid, .localhost,
		// example.com/net/org) cannot belong to a real person; a letter to one leaves this host,
		// bounces at the relay and lands in the operator's inbox as "Undelivered Mail Returned to
		// Sender" — five of them per test run. Answered as sent, so nothing upstream retries.
		if ( self::unroutable( $to ) ) { return true; }
		// Azure Communication Services first when it is configured (built for transactional volume —
		// 10k sign-ups a day is a sign-in code each); the SMTP/host relay below is the fallback, so a
		// provider outage degrades to the old path instead of locking members out.
		if ( self::acs_configured() && self::acs_send( $to, $subject, $html ) ) { return true; }
		return wp_mail( $to, $subject, $html, [
			'Content-Type: text/html; charset=UTF-8',
			'From: ' . self::FROM_NAME . ' <' . self::FROM_EMAIL . '>',
		] );
	}

	// ── Azure Communication Services Email (REST, HMAC-signed — no SDK) ─────────────────────

	/** [endpoint, access key] from MAIL_ACS_CONNECTION ("endpoint=https://….communication.azure.com/;accesskey=…"). */
	public static function acs_parse( $conn ) {
		$ep = ''; $key = '';
		foreach ( explode( ';', (string) $conn ) as $part ) {
			$kv = explode( '=', $part, 2 );
			if ( count( $kv ) !== 2 ) { continue; }
			$k = strtolower( trim( $kv[0] ) );
			if ( $k === 'endpoint' )  { $ep = rtrim( trim( $kv[1] ), '/' ); }
			if ( $k === 'accesskey' ) { $key = trim( $kv[1] ); }
		}
		return ( stripos( $ep, 'https://' ) === 0 && $key !== '' ) ? [ $ep, $key ] : null;
	}

	public static function acs_configured() {
		return self::acs_parse( Secrets::get( 'MAIL_ACS_CONNECTION' ) ) !== null && is_email( (string) Secrets::get( 'MAIL_ACS_SENDER' ) );
	}

	/**
	 * The request headers for an ACS call, per the documented HMAC-SHA256 scheme:
	 * string-to-sign = "VERB\npath?query\ndate;host;content-hash", keyed with the base64-decoded key.
	 * Pure (date passed in) so tools/test-arta.php can check it.
	 */
	public static function acs_headers( $method, $path_query, $host, $body, $key_b64, $date ) {
		$hash = base64_encode( hash( 'sha256', (string) $body, true ) );
		$sts  = strtoupper( $method ) . "\n" . $path_query . "\n" . $date . ';' . $host . ';' . $hash;
		$sig  = base64_encode( hash_hmac( 'sha256', $sts, (string) base64_decode( (string) $key_b64 ), true ) );
		return [
			'Content-Type'        => 'application/json',
			'x-ms-date'           => $date,
			'x-ms-content-sha256' => $hash,
			'Authorization'       => 'HMAC-SHA256 SignedHeaders=x-ms-date;host;x-ms-content-sha256&Signature=' . $sig,
		];
	}

	/** Send one message through ACS. True only on 202 Accepted; anything else falls back to SMTP. */
	public static function acs_send( $to, $subject, $html ) {
		$cfg = self::acs_parse( Secrets::get( 'MAIL_ACS_CONNECTION' ) );
		if ( ! $cfg ) { return false; }
		[ $ep, $key ] = $cfg;
		$host = (string) wp_parse_url( $ep, PHP_URL_HOST );
		$pq   = '/emails:send?api-version=2023-03-31';
		$body = wp_json_encode( [
			'senderAddress' => (string) Secrets::get( 'MAIL_ACS_SENDER' ),
			'recipients'    => [ 'to' => [ [ 'address' => (string) $to ] ] ],
			'content'       => [
				'subject'   => (string) $subject,
				'html'      => (string) $html,
				'plainText' => trim( html_entity_decode( wp_strip_all_tags( preg_replace( '#<(br|/p|/tr|/h[1-6])\b[^>]*>#i', "\n", (string) $html ) ), ENT_QUOTES, 'UTF-8' ) ),
			],
			'replyTo'       => [ [ 'address' => self::FROM_EMAIL, 'displayName' => self::FROM_NAME ] ],
			'userEngagementTrackingDisabled' => true,
		] );
		$res = wp_remote_post( $ep . $pq, [
			'timeout' => 8, // bounded — a slow provider must never hang a sign-in
			'headers' => self::acs_headers( 'POST', $pq, $host, $body, $key, gmdate( 'D, d M Y H:i:s' ) . ' GMT' ),
			'body'    => $body,
		] );
		$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
		if ( $code !== 202 ) {
			error_log( 'AQ Mailer: ACS send failed (' . ( is_wp_error( $res ) ? $res->get_error_message() : 'HTTP ' . $code ) . ') — falling back to SMTP' );
			return false;
		}
		return true;
	}

	/** True for an address whose domain is reserved for documentation and testing. */
	public static function unroutable( $to ) {
		$to   = strtolower( trim( (string) $to ) );
		$at   = strrpos( $to, '@' );
		$host = false === $at ? '' : substr( $to, $at + 1 );
		if ( '' === $host ) { return true; }
		if ( preg_match( '/(^|\.)(test|example|invalid|localhost|local)$/', $host ) ) { return true; }
		return in_array( $host, [ 'example.com', 'example.net', 'example.org' ], true );
	}

	/**
	 * A member-supplied name or title, made safe to put in a letter.
	 *
	 * Two things go wrong when somebody else's chosen text reaches an email. A newline in a SUBJECT
	 * is header injection. And a URL anywhere in the BODY becomes a live hyperlink, because the
	 * renderer auto-links — so a display name of "Free money at evil.example" arrives in a stranger's
	 * inbox as a clickable link that ArtaQuest sent them. The booking page makes this reachable by
	 * design: anybody may take a member's published hour, and their name goes into the letter.
	 *
	 * Deliberately the same treatment Chat::safe_sender_name gives a message sender, for the same
	 * reason — this is the other place where a person who is not your correspondent can put words in
	 * front of you. Escaping is NOT enough on its own: esc_html renders the link inert as markup, and
	 * the auto-linker then makes it live again.
	 */
	public static function safe_var( $text, $max = 60 ) {
		$n = wp_specialchars_decode( (string) $text, ENT_QUOTES ); // WP stores display names encoded
		$n = str_replace( [ "\r", "\n", "\t" ], ' ', (string) $n );   // header injection, first
		$n = preg_replace( '#\b(?:https?://|www\.)\S*#i', '', $n );   // explicit links
		$n = preg_replace( '#\S+@\S+#', '', $n );                     // anything shaped like an address
		// Any dotted host, WITHOUT a list of TLDs to keep current: a list is a promise to have thought
		// of every suffix, and the first test of this stripped "evil.example" straight through because
		// `.example` was not on it. Two-character labels or longer, so ordinary initials ("A. B.")
		// are left alone.
		$n = preg_replace( '#\b[\w-]{2,}(?:\.[\w-]{2,})+\b#', '', $n );
		// Header NAMES are inert once the newlines are gone, but "Bcc:" sitting in a subject line
		// still reads as a message that has been tampered with.
		$n = preg_replace( '#\b(?:bcc|cc|to|from|subject|reply-to|content-type)\s*:#i', '', $n );
		$n = trim( preg_replace( '/\s+/', ' ', $n ) );
		return '' !== $n ? mb_substr( $n, 0, (int) $max ) : 'A member';
	}

	/** Template by key with any operator override applied (subject/body only). */
	public static function template( $key ) {
		if ( ! isset( self::TEMPLATES[ $key ] ) ) { return null; }
		$tpl = self::TEMPLATES[ $key ];
		$ov  = get_option( self::OPTION, [] );
		if ( isset( $ov[ $key ] ) && is_array( $ov[ $key ] ) ) {
			if ( ! empty( $ov[ $key ]['subject'] ) ) { $tpl['subject'] = (string) $ov[ $key ]['subject']; }
			if ( ! empty( $ov[ $key ]['body'] ) )    { $tpl['body']    = (string) $ov[ $key ]['body']; }
			$tpl['customized'] = true;
		}
		return $tpl;
	}

	// ── Rendering ────────────────────────────────────────────────────────────

	/** Substitute {{vars}} (+ auto vars) into plain text. */
	private static function fill( $text, $vars ) {
		$vars += [
			'site_url'     => home_url(),
			'security_url' => admin_url( 'admin.php?page=aq-security' ),
		];
		foreach ( $vars as $k => $v ) { $text = str_replace( '{{' . $k . '}}', (string) $v, $text ); }
		return $text;
	}

	/** Template body → escaped, auto-linked, paragraph'd HTML (+ big chip + CTA button).
	 *  Templates may declare 'html_vars' — vars injected as RAW pre-built HTML blocks (the
	 *  AQBIG marker pattern); only code-built markup is ever passed through them. */
	private static function body_html( $tpl, $vars ) {
		$big  = (string) ( $tpl['big'] ?? '' );
		$work = $vars;
		if ( $big !== '' ) { $work[ $big ] = "\x01AQBIG\x01"; } // marker survives esc_html
		foreach ( (array) ( $tpl['html_vars'] ?? [] ) as $hv ) {
			if ( isset( $work[ $hv ] ) ) { $work[ $hv ] = "\x01AQHTML{$hv}\x01"; }
		}
		$html = esc_html( self::fill( $tpl['body'], $work ) );
		$html = preg_replace_callback(
			'#https?://[^\s<]+#',
			fn( $m ) => '<a href="' . esc_url( html_entity_decode( $m[0] ) ) . '" style="color:#42A6FF;word-break:break-all">' . $m[0] . '</a>',
			$html
		);
		$out = '';
		foreach ( preg_split( "/\n{2,}/", $html ) as $p ) {
			$p = nl2br( trim( $p ) );
			if ( $p !== '' ) { $out .= '<p style="margin:0 0 14px;color:#1f2a37;font-size:15px;line-height:1.65">' . $p . '</p>'; }
		}
		if ( $big !== '' ) {
			$chip = '<span style="display:inline-block;background:#010C17;color:#FFA642;font-size:26px;font-weight:700;letter-spacing:6px;padding:12px 20px;border-radius:10px;font-family:ui-monospace,Menlo,Consolas,monospace">'
				. esc_html( (string) ( $vars[ $big ] ?? '' ) ) . '</span>';
			$out = str_replace( "\x01AQBIG\x01", $chip, $out );
		}
		foreach ( (array) ( $tpl['html_vars'] ?? [] ) as $hv ) {
			// a marker alone in its paragraph swaps the WHOLE <p> for the raw block
			$p_open = '<p style="margin:0 0 14px;color:#1f2a37;font-size:15px;line-height:1.65">';
			$out = str_replace( $p_open . "\x01AQHTML{$hv}\x01" . '</p>', (string) ( $vars[ $hv ] ?? '' ), $out );
			$out = str_replace( "\x01AQHTML{$hv}\x01", (string) ( $vars[ $hv ] ?? '' ), $out ); // inline fallback
		}
		if ( ! empty( $tpl['cta'] ) ) {
			$url = self::fill( (string) $tpl['cta'][1], $vars );
			if ( $url !== '' && $url[0] === '/' ) { $url = home_url( $url ); }
			$out .= '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:6px 0 14px"><tr>'
				. '<td bgcolor="#42A6FF" style="border-radius:8px"><a href="' . esc_url( $url ) . '" '
				. 'style="display:inline-block;padding:11px 22px;color:#ffffff;font-size:14px;font-weight:600;text-decoration:none">'
				. esc_html( (string) $tpl['cta'][0] ) . '</a></td></tr></table>';
		}
		return $out;
	}

	/** The one branded shell: dark header, white card, quiet footer. Gold + blue only. */
	private static function layout( $inner ) {
		$home = esc_url( home_url( '/' ) );
		$font = "-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";
		return '<!doctype html><html><body style="margin:0;padding:0;background:#eef2f7">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#eef2f7"><tr><td align="center" style="padding:28px 12px">'
			. '<table role="presentation" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%">'
			. '<tr><td style="background:#010C17;border-radius:12px 12px 0 0;padding:18px 28px">'
			. '<a href="' . $home . '" style="text-decoration:none;font-family:' . $font . ';font-size:18px;font-weight:800;color:#FFA642">ArtaQuest</a></td></tr>'
			. '<tr><td style="background:#ffffff;border-radius:0 0 12px 12px;padding:26px 28px 16px;font-family:' . $font . '">' . $inner . '</td></tr>'
			. '<tr><td style="padding:16px 10px;font-family:' . $font . ';color:#8a97a6;font-size:12px;line-height:1.6">'
			. 'Sent by ArtaQuest · <a href="' . $home . '" style="color:#8a97a6">artaquest.com</a><br>'
			. 'ArtaQuest Foundation — free learning</td></tr>'
			. '</table></td></tr></table></body></html>';
	}

	// ── wp-admin → AQ Security → Emails (operators only) ─────────────────────

	public static function admin_menu() {
		add_submenu_page(
			'aq-security', 'ArtaQuest Emails', 'Emails', 'manage_options', 'aq-emails',
			[ self::class, 'render_page' ]
		);
	}

	/** Save / reset / test-send actions (nonce + capability checked), then redirect back. */
	public static function handle_actions() {
		if ( empty( $_POST['aq_email_action'] ) || ! current_user_can( 'manage_options' ) ) { return; }
		check_admin_referer( 'aq_emails' );
		$action = sanitize_key( (string) $_POST['aq_email_action'] );
		$key    = sanitize_key( (string) ( $_POST['key'] ?? '' ) );
		if ( ! isset( self::TEMPLATES[ $key ] ) ) { return; }
		$msg = '';
		switch ( $action ) {
			case 'save': // plain text only — placeholders survive, markup is stripped
				$ov = get_option( self::OPTION, [] );
				$ov = is_array( $ov ) ? $ov : [];
				$ov[ $key ] = [
					'subject' => sanitize_text_field( (string) wp_unslash( $_POST['subject'] ?? '' ) ),
					'body'    => sanitize_textarea_field( (string) wp_unslash( $_POST['body'] ?? '' ) ),
				];
				update_option( self::OPTION, $ov, false );
				$msg = 'Saved “' . self::TEMPLATES[ $key ]['label'] . '”.';
				break;
			case 'reset':
				$ov = get_option( self::OPTION, [] );
				unset( $ov[ $key ] );
				update_option( self::OPTION, $ov, false );
				$msg = 'Restored the default “' . self::TEMPLATES[ $key ]['label'] . '” wording.';
				break;
			case 'test': // send the real template, sample vars, to the operator clicking the button
				$me = wp_get_current_user();
				$ok = $me && is_email( $me->user_email )
					&& self::send( $key, $me->user_email, self::TEMPLATES[ $key ]['sample'] ?? [] );
				$msg = $ok ? 'Test “' . self::TEMPLATES[ $key ]['label'] . '” sent to ' . $me->user_email . '.'
					: 'Test send failed — check the SMTP credentials in the vault.';
				break;
		}
		wp_safe_redirect( add_query_arg( 'aq_msg', rawurlencode( $msg ), admin_url( 'admin.php?page=aq-emails' ) ) );
		exit;
	}

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) { return; }
		$smtp = Secrets::get( 'MAIL_SMTP_PASSWORD' ) !== '';
		echo '<div class="wrap aq-mail">' . self::styles();
		echo '<div class="aq-hero"><div class="aq-mark">A</div><div><div class="aq-title">ArtaQuest Emails</div>'
			. '<div class="aq-tag">Every email the platform sends — one sender, one template, editable wording</div></div>'
			. '<div class="aq-health ' . ( $smtp || self::acs_configured() ? 'ok' : 'warn' ) . '">'
			. ( self::acs_configured() ? '✓ Azure Communication Services (SMTP fallback ' . ( $smtp ? 'on' : 'off' ) . ')' : ( $smtp ? '✓ SMTP as ' . esc_html( self::FROM_EMAIL ) : '⚠ host relay (no SMTP creds)' ) ) . '</div></div>';
		if ( ! empty( $_GET['aq_msg'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( (string) wp_unslash( $_GET['aq_msg'] ) ) . '</p></div>';
		}
		echo '<p class="aq-lead">All mail goes out as <strong>' . esc_html( self::FROM_NAME ) . ' &lt;' . esc_html( self::FROM_EMAIL ) . '&gt;</strong> '
			. '(WordPress-core notices included). To deliver through the real support@ mailbox, add <code>MAIL_SMTP_PASSWORD</code> '
			. '(and optionally <code>MAIL_SMTP_HOST</code>/<code>MAIL_SMTP_PORT</code>/<code>MAIL_SMTP_USER</code>) in <a href="' . esc_url( admin_url( 'admin.php?page=aq-security' ) ) . '">AQ Security</a> — '
			. 'never in the database, it is public. Bodies are plain text: <code>{{placeholders}}</code> are filled per send, URLs become links, '
			. 'blank lines start new paragraphs. The gold chip and blue buttons come from the shared template automatically.</p>';
		foreach ( self::TEMPLATES as $key => $def ) {
			$tpl = self::template( $key );
			echo '<div class="aq-card"><div class="aq-card-head"><div>'
				. '<span class="aq-name">' . esc_html( $def['label'] ) . '</span>'
				. '<span class="aq-pill ' . ( $def['audience'] === 'operator' ? 'op' : 'mem' ) . '">' . esc_html( $def['audience'] ) . '</span>'
				. ( ! empty( $tpl['customized'] ) ? '<span class="aq-pill cust">customised</span>' : '' )
				. '</div><code class="aq-key">' . esc_html( $key ) . '</code></div>';
			echo '<form method="post">' . wp_nonce_field( 'aq_emails', '_wpnonce', true, false )
				. '<input type="hidden" name="key" value="' . esc_attr( $key ) . '">'
				. '<label>Subject<input type="text" name="subject" value="' . esc_attr( $tpl['subject'] ) . '"></label>'
				. '<label>Body<textarea name="body" rows="' . max( 4, substr_count( $tpl['body'], "\n" ) + 2 ) . '">' . esc_textarea( $tpl['body'] ) . '</textarea></label>'
				. '<div class="aq-meta">Placeholders: ' . implode( ' ', array_map( fn( $v ) => '<code>{{' . esc_html( $v ) . '}}</code>', $def['vars'] ) )
				. ( ! empty( $def['cta'] ) ? ' · button: “' . esc_html( $def['cta'][0] ) . '”' : '' ) . '</div>'
				. '<div class="aq-actions">'
				. '<button class="button button-primary" name="aq_email_action" value="save">Save wording</button>'
				. ( ! empty( $tpl['customized'] ) ? '<button class="button" name="aq_email_action" value="reset">Restore default</button>' : '' )
				. '<button class="button" name="aq_email_action" value="test">Send me a test</button>'
				. '</div></form></div>';
		}
		echo '</div>';
	}

	/** Scoped styling matching the AQ Security page: brand gold/blue hero, native-admin body. */
	private static function styles() {
		return '<style>
		.aq-mail{max-width:880px}
		.aq-mail .aq-hero{display:flex;align-items:center;gap:16px;background:linear-gradient(120deg,#010C17,#0C1E32);border:1px solid #16324f;border-radius:12px;padding:18px 22px;margin:14px 0 20px;color:#eaf1f9}
		.aq-mail .aq-mark{width:40px;height:40px;border-radius:50%;border:2px solid #42A6FF;color:#FFA642;font-weight:800;font-size:22px;display:flex;align-items:center;justify-content:center}
		.aq-mail .aq-title{font-size:18px;font-weight:700}
		.aq-mail .aq-tag{color:#9fb1c5;font-size:12.5px}
		.aq-mail .aq-health{margin-left:auto;font-size:12.5px;padding:6px 12px;border-radius:999px;white-space:nowrap}
		.aq-mail .aq-health.ok{background:rgba(66,166,255,.18);color:#6EB9FF}
		.aq-mail .aq-health.warn{background:rgba(255,166,66,.15);color:#FFA642}
		.aq-mail .aq-lead{max-width:72em}
		.aq-mail .aq-card{background:#fff;border:1px solid #dcdfe5;border-radius:10px;padding:16px 18px;margin:0 0 16px}
		.aq-mail .aq-card-head{display:flex;align-items:center;justify-content:space-between;margin-bottom:10px}
		.aq-mail .aq-name{font-weight:600;font-size:14px;margin-right:8px}
		.aq-mail .aq-key{color:#6b7682;font-size:12px}
		.aq-mail .aq-pill{font-size:11px;padding:2px 9px;border-radius:999px;margin-right:6px;vertical-align:1px}
		.aq-mail .aq-pill.mem{background:rgba(66,166,255,.12);color:#42A6FF}
		.aq-mail .aq-pill.op{background:#0C1E32;color:#FFA642}
		.aq-mail .aq-pill.cust{background:rgba(255,166,66,.18);color:#7A4400}
		.aq-mail label{display:block;font-weight:600;font-size:12.5px;margin:8px 0}
		.aq-mail input[type=text],.aq-mail textarea{display:block;width:100%;margin-top:4px;font-weight:400}
		.aq-mail textarea{font-family:ui-monospace,Menlo,Consolas,monospace;font-size:13px}
		.aq-mail .aq-meta{color:#6b7682;font-size:12px;margin:6px 0 10px}
		.aq-mail .aq-actions{display:flex;gap:8px}
		</style>';
	}
}
