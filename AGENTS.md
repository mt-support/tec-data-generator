# Claude Code Instructions: TEC Data Generator

## Skills

The user can takes advantage of generate/delete data using skills located [skills](./skills/)

## What this plugin is

A standalone QA-only tool, not part of Event Tickets. It exists solely to generate (and clean up) bulk
test data — Events, Venues, Organizers, Event Series, RSVP tickets + attendees (V1 or V2, matching the site) — so QA can stress-test
Event Tickets migrations at scale (thousands of tickets/attendees) and test series functionality. See `README.md` for usage.

It also consolidates generation logic ported from two sibling extensions —
[`tribe-ext-test-data-generator`](https://github.com/mt-support/tribe-ext-test-data-generator) (Events/Venues/
Organizers) and [`tec-ext-et-data-generator`](https://github.com/mt-support/tec-ext-et-data-generator)
(RSVP/paid Tickets/Attendees) — so QA has one tool instead of three. See
`docs/specs/2026-09-03-external-generator-consolidation-design.md` for what was and wasn't ported, and why.

It is meant to be shared with QA as a folder/zip and eventually deleted once the migration has been proven at
scale — it is not a long-lived product feature. Treat requests to "productionize" it, add build tooling, or
add it to the main plugin's Composer/npm setup as out of scope unless the user explicitly asks for that.

## Hard constraints

- **No Composer or npm dependency**. This must run by being dropped into `wp-content/plugins/` on a bare QA
  site with nothing but Event Tickets + The Events Calendar active — no `vendor/autoload.php`, no build step.
  In particular, never add `fakerphp/faker` (it's `require-dev`-only in Event Tickets' own `composer.json`
  and isn't available on a real site) — use `includes/class-data.php`'s built-in name/email pools instead.
- **No Faker, ever, including when porting from the sibling repos above.** Both of them depend on
  `fzaninotto/faker`; every piece of their randomness that got ported was rewritten against built-in pools in
  `class-data.php` instead (see the spec doc). Don't reintroduce Faker while extending this further.
- **Always create data through production code paths**, not raw `wp_insert_post()` where a real API exists.
  RSVP tickets go through `tribe( 'tickets.rsvp' )->ticket_add( $post_id, $data )`
  (`Tribe__Tickets__Tickets::ticket_add()` → `Tribe__Tickets__RSVP::save_ticket()`), and Events go through
  `tribe_events()->set_args( [...] )->create()` (The Events Calendar's repository ORM) — this is what makes
  the generated data indistinguishable from real user-created data, which is the entire point of the tool.
  Attendees have no such wrapper API; `wp_insert_post()` + the meta keys documented in `README.md` is correct
  there (see `../event-tickets/tests/_support/Commerce/Attendee_Maker.php` for the reference shape).
- **RSVP output follows the site's active RSVP version — V1 before the `rsvp-to-tc` migration, V2 after
  it** (changed 2026-11-10; it used to be V1-only). Event Tickets only displays the RSVP shape whose
  repository it has bound (`tickets.ticket-repository.rsvp`), so V1 data on a V2 site was real but invisible —
  QA reported "attendees aren't attached". `Plugin_Availability::has_rsvp_v2()` (an `instanceof` against the
  V2 `Ticket_Repository`, so an RSVP-disabled site isn't mistaken for V2) picks the shape; QA who need V1 data
  to migrate on a migrated site run `revert` first. Paid tickets are separate: they go through whatever
  provider an existing event already uses (`Generator::add_paid_tickets()`, backing `add-tickets` and
  `--ticket-type=paid`) — don't let paid creation leak anywhere else. Their capacity fields
  (`Generator::paid_ticket_stock_data()`) are what the ticket form sends: an empty `mode` for unlimited, and
  `event_capacity` with an empty ticket capacity for shared. Leaving either out made tickets with stock 0.
- **All RSVP tickets go through `Generator::add_rsvp_ticket()`; attendees go through the path a person
  uses** (changed 2026-12-05, after comparing each record with one made in the UI):
  - **V1 RSVP tickets:** `tribe( 'tickets.rsvp' )->ticket_add()`. "Can't go" is also saved as
    `_tribe_ticket_show_not_going`, the key the RSVP block writes and the RSVP form and the `rsvp-to-tc`
    migration read (`ticket_add()` only writes `_tribe_rsvp_show_not_going`, which nothing reads).
  - **V2 RSVP tickets:** the fields the classic editor's RSVP metabox posts, turned into `ticket_add()` data by
    Event Tickets' own `Classic_Editor_Post_Data`, then the `tec_tickets_rsvp_v2_classic_save_data` filter
    (Event Tickets Plus adds its waitlist fields there), then the Tickets Commerce module's `ticket_add()`.
    So V2 RSVPs are named "RSVP" with no description, like every RSVP made in the editor.
  - **Sale window** (`Generator::rsvp_sale_window()`): open from today and closing when the event starts, as
    an organizer sets it. The V2 form proposes "closes tomorrow", which would make generated RSVPs useless a
    day later. Pages and posts get six months; events already started get a window that closed when they did.
  - **"Can't go"** is on for about half the RSVPs, and only those get "not going" attendees (about 10%).
    Visitors can't answer "not going" on any other RSVP, so a not-going attendee there is a state the UI never
    produces.
  - **V2 RSVP attendees** (`Generator::create_rsvp_v2_attendee()`) are sent through the RSVP form's own request,
    `rest_do_request()` to `POST /tribe/tickets/v1/rsvp/v2/order` with step `success`, as a guest unless the
    site requires a login. That gives the `free` gateway, the order hash, currency and subtotal and the
    "hide me from the list" choice a real RSVP has; a manual order has none of them. When the RSVP isn't open
    (past events) or its post isn't visible to visitors (draft, scheduled, private, password protected),
    visitors can't RSVP, so the attendee falls back to the admin's Add Attendee path.
    Event Tickets sets and clears its cart cookie on every RSVP; `Generator::restore_cookie_headers()` drops
    those `Set-Cookie` headers afterwards, or an admin request making dozens of RSVPs gets a 502 from nginx
    ("upstream sent too big header"). It costs about 0.25 s per attendee, almost all of it in Event Tickets' own order processing (calling
    `Order_Endpoint::process_rsvp_step()` directly saves only ~0.05 s), so don't swap it for a faster direct
    insert: that is the manual order this replaced. It checks `$ticket->is_in_stock()` first and makes no
    attendee once the RSVP is sold out: Event Tickets would create the order, find no stock and trash it,
    leaving an untagged order that cleanup can't find.
  - **Paid and fallback attendees** (`create_provider_attendee()`) go through the provider's
    `create_attendee()` with the arguments the admin's Add Attendee dialog sends (source `admin`, added by the
    current user, ticket email sent), inside `Generator::as_admin_screen()` so `is_admin()` is true. Outside
    wp-admin, The Events Calendar: Community's ticket fee filter (`Fee_Handler::possibly_add_per_ticket_fee()`)
    caches the ticket's full price, so Event Tickets Plus couldn't set the WooCommerce order to $0 and
    WP-CLI runs made full-price orders. Every order is tagged (kind `order`), or cleanup leaves it behind.
  - The old `with_v1_rsvp_repositories()` rebinding wrapper is gone: forcing V1 repositories on a V2 site is
    precisely what produced the invisible data.
- **Don't call `tribe( 'tickets.rsvp' )->create_attendee_for_ticket()` for the standalone `add-attendees`
  path** (fixed 2026-09-04, was fatal on Event Tickets 5.30) — it forwards its `$ticket` argument straight
  into `Tribe__Tickets__Attendees::create_attendee( $ticket, $data )`, which only accepts a
  `Tribe__Tickets__Ticket_Object|int`; a `WP_Post` fails `is_numeric()` and falls through to
  `$ticket->get_provider()`, a fatal `\Error` — not an `\Exception`, so a `catch ( \Exception $e )` around it
  never catches it and the CLI/AJAX request just dies. `Generator::add_attendees()`'s RSVP branch instead
  calls the private `create_single_attendee()` writer directly (the same `wp_insert_post()` path
  `generate_batch()` uses), sidestepping the ET API entirely.
- **The `container`/`editor` generation options don't change how tickets are made.** `container` (`mixed`/`event`/`page`)
  only restricts which container post types `generate_batch()` creates (note: `generate-events` only accepts
  `event`, not `page`, since Events have their own post type); `editor` (`classic`/`block`) switches
  container `post_content` between plain text and Gutenberg markup (tagged via `Data::EDITOR_META_KEY`), and
  the few event settings the two editors save differently (map toggles, the attendees-list setting; see
  "Generated records must match records made in wp-admin" below).
  An unset editor resolves to `Plugin_Availability::default_editor()` — the editor TEC opens events in —
  because classic content opened in TEC's block editor gets a Venue block with no venue set, which reads as
  "venue not attached". So CLI `--editor` has no `default:` and AJAX falls back to `''`, never `classic`.
  Neither may branch ticket creation — tickets always go through the production `ticket_add()` path
  regardless of editor. Don't invent a "block ticket" storage shape.
- **Event start dates are randomized within a `date_start`/`date_end` range, not sequential.** `Generator::normalize_date_range()`
  (called from `generate_batch()` and `generate_series()`, both before `create_single_event()` can be reached)
  turns the `date_start`/`date_end` options — raw strings from CLI flags (`--start-date`/`--end-date`) or
  AJAX/Scenario_Job state — into `DateTimeImmutable` bounds, defaulting to "now" through two weeks out when
  either is unset. `create_single_event()` picks a random moment in that range via `random_event_start()`
  instead of the old sequential `+{$seq} hours` offset. Every entry point that can create Event containers
  (`generate`, `generate-events`, `generate-tickets`'s new-container path, `generate-series`, `scenario`,
  and `Scenario_Job::process_chunk()`) must thread `date_start`/`date_end` through to `generate_batch()`/
  `generate_series()` — don't add a new container-creating path that bypasses `normalize_date_range()`.
- **Never let a WP-CLI docblock `---`/`default:` block hold prose.** WP-CLI's synopsis parser treats
  those YAML blocks as *real* values it injects into `$assoc_args`, not documentation. `default: +2 weeks
  from --start-date` on `--end-date` therefore made every event-creating command fatal in
  `normalize_date_range()` (`DateTimeImmutable` can't parse it), and `default: random (20-200)` on
  `--capacity` made `parse_ticket_options()`'s `isset()` fire and cast to capacity `0`, i.e. every
  `add-rsvp`/`add-tickets` ticket sold out on creation (both fixed 2026-09-10). If the real default is
  computed in PHP, describe it in the `:` line and leave the `---` block out entirely — only literal,
  parseable values belong there.
- **RSVP creation calls `ticket_add()` exactly once, in one shape.** A second, unconditional
  `ticket_add()` "so the V2 admin can see it" was added and removed again (2026-09-10): on a V1 site it
  created a duplicate empty ticket beside the real one, and on a V2 site a `tec_tc_ticket` that *shadowed* the
  V1 ticket while holding zero attendees. `add_rsvp_ticket()` picks V1 *or* V2 — never write both.
- **Anything that writes attendees with raw `wp_insert_post()` must call
  `Generator::clear_attendee_cache()` afterwards.** `Tribe__Tickets__Tickets::get_event_attendees()`
  caches per post in a `Tribe__Post_Transient` for an hour (2 minutes on admin screens), and
  `ticket_add()` warms that cache earlier in the same run — while the ticket still has zero attendees.
  Nothing invalidates it, because the attendee writer deliberately bypasses the ET API, so the
  Attendees screen reported 0 for a fresh run (observed on 3 of 6 series events, 2026-09-10).
- **Featured images come from a shared per-run pool (`Generator::pick_image()`), never one attachment
  per post.** Building an attachment per post — picsum round trip plus
  `wp_generate_attachment_metadata()` resizing — was ~70% of a run's wall clock (10.9s vs 3.3s for 6
  units) and the main reason large runs crawled; it also ran for tickets, which have no use for a
  thumbnail. `IMAGE_POOL_SIZE` images are created once per run (recovered across chunks via
  `find_run_posts( 'attachment' )`, same as the venue/organizer pools) and shared by
  `set_post_thumbnail()`. Pool attachments have no `post_parent`, so `Cleanup` removes them by their
  own `GENERATED_META_KEY` tag rather than by cascade. `FEATURED_IMAGE_KINDS` is the whitelist of post
  kinds that get one — don't add tickets/attendees back to it.
- **Generated records must match records made in wp-admin** (fixed 2026-12-05; checked by diffing each
  record's meta and custom-table rows against the same record made through the editor). A record that only
  *looks* right can still behave differently, so when you touch a create path, create the same record in
  the UI and compare:
  - **Venues** go through `Tribe__Events__API::createVenue()`, the call the venue editor's save ends in, not
    the `tribe_venues()` repository. The repository skipped the map toggles, `_VenueStateProvince`, the empty
    Province and the `tribe_events_venue_created` action (Events Calendar Pro's geo address).
    `Data::VENUE_ADDRESSES` uses two-letter state codes and zips, because that's what the venue form's US
    state dropdown saves; full names ("Illinois") didn't select anything in the dropdown. The description is
    saved as post content afterwards, since `createVenue()` would also store it as `_VenueDescription` meta.
  - **Events** get what the event editor saves and the `tribe_events()` repository doesn't: an empty
    `_EventURL`, the ticket settings (`Generator::save_ticket_settings()`, through Event Tickets'
    `save_form_settings()`), map toggles off for block events, and, on a site set to a UTC offset, that
    offset as the time zone (`Generator::match_site_utc_offset()`; the repository stores a guessed region
    such as "UTC+2" → "Europe/Helsinki"). `Generator::as_editor()` makes Event Tickets save as the run's
    editor whatever the site's own editor setting is. `_EventOccurrencesCount` is expected: Events Calendar
    Pro writes it for UI-made events too.
  - **Recurring events** pass an Events Calendar Pro `Recurrence` rule as `recurrence` to
    `tribe_events()->create()`, so Events Calendar Pro writes the rule, the occurrences and the automatic
    Series itself; never write `_EventRecurrence` by hand. The monthly rule is the classic editor's default
    ("first/second/… <weekday>"): a "same day of the month" rule has no matching option in the classic form
    and was re-read as a different weekday rule on the first save. The automatic Series gets the event's
    ticket settings (Event Tickets copies the Series' provider back to its events) and is tagged, without a
    featured image. Start times are whole minutes: the editor drops seconds on save, which rebuilt every
    occurrence and broke the post-save redirect.
  - **Virtual events** are saved through `\Tribe\Events\Virtual\Metabox::update_fields()`, the call
    Events Calendar Pro's own CSV importer makes, with the values the editor saves when an event is marked
    virtual. Never write the `_tribe_events_virtual_*` meta keys directly.
  - **Series** are a `wp_insert_post()` of the Series post type, the way the Series editor saves one
    (`tec_series()` can't create posts), with `_tec-series-show-title` on and the ticket settings saved.
    Events are attached through Events Calendar Pro's `Relationship::with_series()`, never by inserting
    `tec_series_relationships` rows. `generate-series` takes `--editor` like the other event commands.
  - **Authors.** Every generated post has an author: `Generator::ensure_author()` makes the first
    administrator the current user when there is none (WP-CLI without `--user`, which also logs a warning),
    and `Scenario_Job` stores the user who started the scenario (`user_id`) and runs its background chunks
    as that user. Without this, records were saved with `post_author` 0, which no UI-made record has.
- **Every post/ticket/attendee created must be tagged** with `TEC\DataGenerator\Data::GENERATED_META_KEY` (and a
  run ID). `Cleanup` relies entirely on this meta to decide what it's allowed to delete — never add a deletion
  path that queries by anything else (e.g. post title prefix, date range), since that risks deleting real site
  content on a QA site that isn't empty.
  - **WooCommerce orders are tagged through WooCommerce** (`Generator::tag_wc_order()`, `$order->update_meta_data()`),
    because with HPOS they don't live in `wp_posts`. A WooCommerce attendee links to its order by the
    `_tribe_wooticket_order` meta, not by `post_parent` (unlike a Tickets Commerce attendee). `Cleanup` finds
    them with `wc_get_orders()` when HPOS is on and with `get_posts()` when it's off: on the legacy posts
    store `wc_get_orders()` ignores `meta_query` and returns every order on the site. It checks the tag (and
    run ID) again on each order right before deleting it; never drop that check. It deletes them with
    `$order->delete( true )`, never `wp_delete_post()`, then removes the billing/shipping post meta
    WooCommerce leaves on the placeholder ID.
  - **Every `tribe_events` query in `Cleanup` sets `tribe_suppress_query_filters`** (fixed 2026-12-04).
    Outside wp-admin (WP-CLI, Action Scheduler), `Tribe__Events__Query::parse_query()` adds
    `_EventEndDate >= now` to any `tribe_events` query, and `suppress_filters` doesn't stop it, so
    `cleanup` silently left every past generated event behind while reporting success. The admin button
    worked because admin-ajax counts as `is_admin()`.
  - **Cleanup's queries include trashed posts** (`[ 'any', 'trash' ]`): `any` skips the trash, and Events
    Calendar Pro trashes a recurring event's automatic Series when the event is deleted. After each delete,
    `Cleanup::delete_orphan_post_meta()` removes post meta still stored on that ID, only once no post row is
    left (Events Calendar Pro writes its block-editor recurrence rules back while the event is deleted).
- **Orphaning (deleting a container post while leaving its RSVP ticket/attendees behind) lives in
  `Cleanup::orphan_posts()`, not `Generator`** — it's deletion logic, and `Cleanup` is where that lives per
  the rule above. It only ever force-deletes the exact post IDs it's handed (re-checking each still carries
  `GENERATED_META_KEY` first) — never a query — since `class-cli.php`'s `scenario` command already knows
  which post IDs it just generated in that run.
- **Both trigger surfaces (WP-CLI and the admin/AJAX page) must share `Generator`/`Cleanup`/`Migration`.**
  Don't duplicate creation, deletion, or migration-scheduling logic between `class-cli.php` and
  `class-ajax.php` — both call into the same `includes/class-*.php` engine classes, and that includes the
  split surfaces: `generate-events`/`generate-tickets` (CLI) and the Generate Events/Generate Tickets sections
  (admin) are thin wrappers over `generate_batch()`/`add_*_tickets()` with different option presets. The one intentional
  exception is the thin orchestration loop itself (resolve `wp_rand()` values from `Data::SCENARIOS`, loop
  chunks, orphan at the end): `class-cli.php`'s `scenario()` runs it synchronously in-process (WP-CLI has no
  timeout and doesn't need persistence), while `class-scenario-job.php` runs the same shape as a
  self-rescheduling Action Scheduler job for the admin page. Both still call only `Generator`/`Cleanup` to
  actually touch the database — that duplication is fine, don't "fix" it by making one drive the other.
- **Scenario runs over HTTP go through `Scenario_Job`, a real background job, not a chunked AJAX loop.**
  Clicking "Generate scenario" on the admin page calls `as_enqueue_async_action()` (raw Action Scheduler,
  bundled by Event Tickets/TEC — guard with `function_exists( 'as_enqueue_async_action' )`, don't add it as a
  Composer dependency) and returns immediately; the actual chunks run via `Scenario_Job::process_chunk()`,
  which reschedules itself until done, then orphans and marks the job `completed`/`failed`. State lives in the
  single WP option `Scenario_Job::OPTION_KEY` (not a transient — an "edge" run can take a long time, and a
  transient could expire mid-run). This is why "edge" scenarios are no longer CLI-only: the browser tab can be
  closed the moment the job is scheduled, and the admin page's polling resumes automatically on reload.
- **Chunk everything reachable over HTTP.** The admin page's AJAX handlers must never attempt too many units
  per request (timeout risk). WP-CLI has no such ceiling and is the recommended path for the full 5000+ run.
  `Scenario_Job::CHUNK_SIZE` is 25 (fixed 2026-09-04, down from 100): on MAMP, a 100-unit chunk (up to 300
  tickets × 20 attendees) reliably exceeded the request timeout when `start()`'s synchronous first-chunk call
  ran over HTTP. The request being killed mid-`generate_batch()` left that chunk's rows in the DB without
  `done` ever being persisted (that only happens after the whole chunk returns), so the next run/retry
  regenerated the same offset — observed as roughly double tickets with half missing attendees. Don't raise
  `CHUNK_SIZE` back up without also solving that persistence gap. `process_chunk()` already has
  `set_time_limit( 0 )`, which doesn't help here since the constraint is the web server's/browser's request
  timeout, not PHP's own script timeout.
  - **Chunks are also capped by time** (added 2026-12-05): `Ajax::chunked_request_handler()` and
    `Scenario_Job::process_chunk()` generate one unit at a time and stop after the unit that crosses
    `TIME_BUDGET` (20 s); the browser or Action Scheduler then sends the next request. A unit's cost depends on
    its tickets and attendees: since V2 RSVP attendees became real RSVP orders (~0.25 s each), 25 units could
    take minutes, and `start()`'s synchronous first chunk didn't return before the request was killed. The unit
    counts (`chunk_size`, `CHUNK_SIZE`) stay as upper bounds. The add RSVP/tickets/attendees handlers and
    "Generate Tickets" on an existing event go through `chunked_request_handler()` too (fixed 2026-12-11; they
    ran in one request). A callback whose unit isn't done yet returns `false`: an existing event's ticket is
    one step and each of its attendees another.
  - **Performance guards wrap the whole loop, once** (fixed 2026-12-11): a loop of `generate_batch( 1 )` calls
    goes inside `Generator::run_with_performance_guards()`, whose inner calls then do nothing. Otherwise every
    unit flushed the whole object cache and recounted terms and comments.
  - **One chain of scenario actions** (fixed 2026-12-05): `start()` doesn't queue an action before its
    synchronous first chunk; `process_chunk()` queues the next one. Queuing in both made two chains, and with
    two queue runners active at once (WP-CLI or system cron beside the site's own) both generated the same
    units: a 218-unit run came out with 25 duplicate containers. Keep exactly one pending action per job:
    always queue through `Scenario_Job::queue_chunk()`, which checks for a pending one first.
  - **A chunk that finds the lock taken queues itself again** after `RETRY_DELAY` seconds (fixed 2026-12-11).
    The chunk holding the lock only queues the next one for its own job, so after cancelling a scenario
    mid-chunk and starting another, the new job stayed at 0 units.
- **Every operation is on both surfaces** (checked 2026-12-05; the README's "wp-admin and WP-CLI side by
  side" table lists them). A new command or flag gets its admin field in the same change, and the other way
  round. `--batch-size` stays CLI-only: the admin page sizes its own requests (see above).
- **`process_chunk()` re-reads the live job option before persisting or rescheduling** (fixed 2026-09-04) —
  `handle_cancel_scenario()` only deletes the option and unschedules *pending* Action Scheduler actions; it
  can't stop a chunk already executing. Without the re-read, that in-flight chunk's stale in-memory `$job`
  would get saved after cancel, resurrecting `status: running` and rescheduling another chunk, so a cancelled
  scenario kept running to completion. The guard compares `status` and `run_id` against the freshly-fetched
  option and bails (no save, no reschedule) if either no longer matches — in both the success path and the
  `catch ( \Throwable $e )` path. Any future edit to `process_chunk()` that adds another `self::save( $job )`
  call must re-fetch and re-check first, or this race comes back.
- **Never call `migrations()->schedule()` directly from a button/command without the same status guard the
  core Migrations UI uses first** (`Migration::can_run()`/`can_revert()` in `class-migration.php`, mirroring
  `Utilities\Migration_UI::show_run()`/`show_rollback()` in the vendored `stellarwp/migrations` package).
  `schedule()` itself doesn't enforce these preconditions — it'll happily (re)schedule regardless of current
  status, which either produces confusing double-runs or throws when `from_batch > to_batch`.
- **`migrations()->schedule( $migration, $operation )` defaults to scheduling ONLY batch 1** (`to_batch`
  defaults to `from_batch`, not the total batch count) — always pass an explicit `$to_batch` computed from
  `$migration->get_total_batches( $batch_size, $operation )` when the intent is a full run, exactly as
  `class-migration.php`'s `schedule_full()` does. This is easy to get wrong by copying the trait's default
  signature without reading its body.
- **Run/revert only schedule** — the actual migration work happens later, in the background, via
  Shepherd/Action Scheduler. Don't add code that blocks waiting for a migration to finish; report "scheduled"
  and let the admin page's status polling (or a follow-up CLI/status check) reflect progress.

## Using this tool (for agents)

If you're asked to actually *run* this tool against a WP install (not just develop it), the CLI is the
primary interface — WP-CLI has no timeout ceiling, unlike the admin/AJAX page. Typical flow:

```bash
# 1a. Generate plain test data. Defaults to 5000 units split evenly across Event/Page/Post,
#     1 RSVP ticket per unit.
wp tec-data-generator generate --count=30 --min-attendees=1 --max-attendees=20

# 1b. ...or generate one of the two pre-defined QA scenarios instead — this is the tool's main
#     purpose (see "the major point of the plugin" framing in README.md): realistic day-to-day
#     load, or an extreme-scale edge case, BOTH including a percentage of orphaned RSVPs (the
#     Event/Page/Post force-deleted while its RSVP ticket + attendees are left behind).
wp tec-data-generator scenario --type=usual   # 25-250 units, 1-3 RSVP tickets/unit, 5%-20% orphaned
wp tec-data-generator scenario --type=edge    # 7k-11k units, 1-9 RSVP tickets/unit, 5%-20% orphaned
# Both `generate` and `scenario` log a run ID (e.g. run_20260715_153000_ab12cd) — save it if you
# want to scope cleanup later. `scenario` also resolves+logs the concrete unit count and orphan
# rate it picked via wp_rand() within the type's preset range (see Data::SCENARIOS) BEFORE
# generating, so don't assume a fixed size — read the logged numbers.

# 1c. ...or generate just one side: event/page containers with no tickets, or tickets
#     (on fresh containers, or attached to an existing event/page) — the admin page's
#     Generate Events / Generate Tickets sections are thin wrappers over the same engine.
wp tec-data-generator generate-events --count=30 --editor=block
wp tec-data-generator generate-tickets --count=10 --container=event --ticket-type=rsvp
wp tec-data-generator generate-tickets --event-id=123 --quantity=5

# 1d. ...or generate event series: grouped events with different venues/organizers linked together.
wp tec-data-generator generate-series --count=5 --events-per-series=3 --with-venues --with-organizers
wp tec-data-generator generate-series --count=10 --events-per-series=2 --ticket-type=paid

# 1e. Every event-creating command above accepts --start-date/--end-date (any strtotime()-parsable
#     value) to control the range each event's start date is randomly drawn from. Omit either and it
#     defaults to now through two weeks out.
wp tec-data-generator generate --count=30 --start-date=2026-11-01 --end-date=2026-12-01

# 2. Migrate it (schedules the full rsvp-to-tc run in the background via Shepherd/Action Scheduler —
#    this returns immediately, it does NOT wait for the migration to finish).
wp tec-data-generator migrate
# Poll status rather than assuming completion:
wp tec migrations executions rsvp-to-tc

# 3. Revert (puts the same data back into V1 shape so it can be migrated again without regenerating):
wp tec-data-generator revert

# 4. Remove everything this tool created (all runs, or just one):
wp tec-data-generator cleanup
wp tec-data-generator cleanup --run=run_20260715_153000_ab12cd
```

Don't call `migrate`/`revert` in a loop expecting synchronous completion — they only schedule. If either
errors, it's a status-guard rejection (see `Migration::can_run()`/`can_revert()`), not a crash — read the
error message, it names the actual blocking state.

No prerequisites beyond Event Tickets + The Events Calendar being active: this plugin's bootstrap
(`tec-data-generator.php`) already filters `tribe_tickets_post_types` at runtime so tickets can attach to
Events/Pages/Posts. Don't add a separate "enable ticketable post types" step — it's already handled.

**Reference implementations already exist — don't reinvent RSVP creation.** Event Tickets' own test suite has
working V1 *and* V2 RSVP creation code that goes through the same production APIs this plugin uses:
- V1: `../event-tickets/tests/_support/Commerce/RSVP/Ticket_Maker.php`,
  `.../Commerce/RSVP/Attendee_Maker.php`, and — closest to this plugin's own approach —
  `.../Commerce/RSVP_To_TC_Migration/Production_Ticket_Maker.php` (`create_production_rsvp_ticket()`).
- V2 (Tickets Commerce RSVP): `.../Commerce/RSVP/V2/Ticket_Maker.php`, `.../Commerce/RSVP/V2/Attendee_Maker.php`,
  and `Production_Ticket_Maker::create_production_tc_rsvp_ticket()`.

When changing either shape, copy/adapt from those traits rather than working out the meta shape from
scratch (the V2 path mirrors `create_production_tc_rsvp_ticket()`). They're
test-only code (not autoloadable from this plugin without Composer), so treat them as a reference to port
logic from, not a dependency to require.

## Structure

```
tec-data-generator.php       # bootstrap: dependency check, hooks, WP-CLI registration
includes/class-data.php      # marker meta constants + built-in name/email generation
includes/class-generator.php # creation logic: generate_batch() units, generate_series(), plus add_rsvp_tickets()/add_paid_tickets()/add_attendees() add-ons
includes/class-cleanup.php   # the one place deletion logic lives
includes/class-migration.php # wraps stellarwp/migrations to run/revert rsvp-to-tc, with status guards
includes/class-scenario-job.php # background (Action Scheduler) scenario job for the admin page
includes/class-cli.php       # `wp tec-data-generator generate|scenario|generate-events|generate-tickets|generate-series|add-rsvp|add-tickets|add-attendees|status|cleanup|migrate|revert`
includes/class-admin.php     # Tools > TEC Data Generator page (also enqueues tribe-common-admin for TEC CSS vars, guarded)
includes/class-ajax.php      # chunked generate/generate-events/generate-tickets/generate-series/add-rsvp/add-tickets/add-attendees/cleanup AJAX + status + scenario schedule/status + migration run/revert/status
views/admin-page.php         # admin page markup (Plugin status, Currently generated, Scenario, Add-to-existing, Generate Events, Generate Tickets, Generate Series, Generate mixed content, Cleanup, Migration, CLI reference sections)
assets/admin.js, admin.css   # vanilla JS: chunk loops (generate/events/tickets/series/add-ons/cleanup), status polling (scenario/migration), no build step; CSS uses TEC admin variables with fallbacks
```

## Verifying changes

There's no automated test suite for this plugin (it's not integrated into Event Tickets' Codeception setup,
and isn't expected to be). Verify changes manually against a real WordPress install:

```bash
wp tec-data-generator generate --count=10   # small smoke test after any Generator change
wp tec-data-generator generate-events --count=10 --editor=block  # smoke test after any container/editor change
wp tec-data-generator generate-tickets --count=5 --container=page # smoke test after any ticket-attach change
wp tec-data-generator generate-series --count=2 --events-per-series=3 --with-venues # smoke test after any series change
wp tec-data-generator scenario --type=usual # smoke test after any scenario/orphaning change (small by design)
wp tec-data-generator migrate               # smoke test after any Migration change; check status settles to "completed"
wp tec-data-generator revert                # confirm revert puts status back to a runnable state
wp tec-data-generator cleanup               # confirm cleanup removes exactly what was created, orphans included
```

For `scenario` specifically, also spot-check that the orphan rate actually took effect: after it logs
"Orphaned N container posts", pick one of the still-existing RSVP tickets/attendees tagged with this run's ID
and confirm its `_tribe_rsvp_for_event`/`_tribe_rsvp_event` post ID no longer resolves to a post (`get_post()`
returns `null`) — that's the orphaned state the migration needs to handle. Never test `--type=edge` as your
first smoke test after a change; it can create ~100k+ posts — verify against `usual` first.

After any `class-scenario-job.php` change, also smoke-test the admin page's background path specifically (the
CLI `scenario` command doesn't exercise `Scenario_Job` at all): click "Generate scenario" (Usual) on
Tools → TEC Data Generator, confirm the progress bar advances without you doing anything (Action Scheduler
processes it as you browse elsewhere in wp-admin), then reload the page mid-run and confirm it resumes
polling and shows the same in-progress state rather than looking idle.

If you don't have a live WP/Lando environment available in your session, say so explicitly rather than
claiming the change works — `php -l` only catches syntax errors, not whether the WordPress/Event
Tickets/The Events Calendar APIs were called correctly.

After any change touching RSVP ticket/attendee creation (`add_rsvp_ticket()`, `create_provider_attendee()`,
`create_attendees_for_ticket()`, `add_attendees()`), smoke-test on **both** an RSVP V1 site and one that has
completed the `rsvp-to-tc` migration (RSVP V2 active), and check that Event Tickets itself sees the data:
`Tribe__Tickets__Tickets::get_all_event_tickets()`/`get_event_attendees()` on a generated event, not just the
generator's own counts. A V2 site can be driven in V1 mode for one CLI call without reverting it:
`wp --require=<file> tec-data-generator generate …`, where the file runs
`WP_CLI::add_wp_hook( 'tec_tickets_rsvp_version', fn() => 'v1' );`.

## Coding style

Follow standard WordPress PHP coding conventions (tabs for indentation, snake_case, Yoda-optional, visibility
declared on all methods/properties) — this plugin doesn't need to follow Event Tickets' stricter
`TEC\...`-namespaced, `tec_events_`-prefixed conventions from `../event-tickets/.claude/CLAUDE.md`, since it's
a separate, non-shipping tool, but keep it simple and readable rather than inventing new patterns.

## Commit

These rules are mandatory when generating a commit message or PR description.

### Strict Constraints

- Subject must be under 72 characters, use imperative mood, and end without a period.
- Scope is required.
- NEVER add "Co-authored-by" on commits or PRs.
- Only use these types: feat, fix, docs, style, refactor, perf, test, build, ci, chore, revert.
- If the change is non-trivial, include a body with bullet points explaining: Why it was made, What changed, and the business/user impact.
- Ask the operator if the agent can commit, don't commit without explicit authorization.

### PR Requirements

- Include Ticket ID, concise Description, Breaking Changes (if any), and Review Focus.
- Explain technical concepts in simple terms that junior developers can understand.
- NEVER run `git commit`, `git amend`, `git push`, or create a PR unless the user explicitly asked you to.
