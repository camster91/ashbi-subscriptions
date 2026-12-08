# Release checklist

Copy this list into the release pull request for each version and tick items only when they have been done for **that** version's commit. Link the evidence (CI run, notes) next to each item. Adapted from Ashbi Mega Menu's checklist.

Release: `x.y.z` · Commit: `<sha>` · Release pull request: `#…` · CI run: `<URL>`

## 1. Version and notes

- [ ] Version agrees in `ashbi-subscriptions.php` (header and `ASHBSB_VERSION`) and `readme.txt` (`Stable tag`). `scripts/package.sh` refuses to build if they differ.
- [ ] `Tested up to` in `readme.txt` matches the newest WordPress version actually tested.
- [ ] The `readme.txt` changelog describes user-facing changes in plain language, with no claims beyond what the code and tests show.
- [ ] Upgrade notice added if existing stores need to do anything.

## 2. Build and package

- [ ] Clean checkout of the release commit: `bash scripts/package.sh` builds `dist/ashbi-subscriptions-x.y.z.zip` and `dist/SHA256SUMS`.
- [ ] `bash scripts/check-package.sh` passes: runtime files only (no tests, docs, scripts, dotfiles, `.wordpress-org/`, vendor, source maps).
- [ ] `cd dist && shasum -a 256 -c SHA256SUMS` passes on the ZIP that will be published.

## 3. Automated checks (all on the release commit)

- [ ] CI green: PHP lint and unit tests, integration tests with HPOS on and off, "WooCommerce missing", Plugin Check on the packaged ZIP (no errors; warnings reviewed), and the naming check.

## 4. Manual QA

On a staging store with Stripe **test** keys, using the release ZIP (not the repository):

- [ ] Rows 1–12 and 23–28 of [stripe-sandbox-checklist.md](stripe-sandbox-checklist.md) pass (23–28: one-off methods hidden for subscriptions, one free trial per customer, express buttons hidden on subscribable products, store time zone billing day, Ready to renew checklist).
- [ ] Fresh install and activation; WooCommerce missing shows a clear notice.
- [ ] Update from the previous release: existing subscriptions, schedules and settings unchanged.
- [ ] Block checkout and classic checkout; a block theme and a classic theme.
- [ ] Deactivate keeps data; delete removes only the plugin's own options and scheduled jobs (on a disposable site).

## 5. Directory assets

- [ ] `.wordpress-org/` banners, icons and screenshots match the current UI; screenshot captions in `readme.txt` match the images.

## 6. Publish (Cameron's OK needed for each step)

- [ ] Git tag `vx.y.z` on the release commit; GitHub release created with the ZIP and `SHA256SUMS` attached, and the changelog.
- [ ] First version only: Cameron uploads the ZIP at https://wordpress.org/plugins/developers/add/ and answers the reviewer on the submission email thread.
- [ ] After directory approval: Cameron adds `SVN_USERNAME` and `SVN_PASSWORD` secrets. Publishing a GitHub release does not upload anything: to publish, Cameron runs **Deploy to WordPress.org** by hand (Actions → Run workflow) with the release tag, first with dry run on to check the package, then with dry run off.
- [ ] After publication: the plugin page shows the right version, banner, icon and screenshots.

## 7. After release

- [ ] Watch issues and the support forum for a few days.
- [ ] Note any problem found after release here, with the follow-up issue.
