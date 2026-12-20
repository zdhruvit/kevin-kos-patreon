# Kevin Kos Patreon Sync

WordPress plugin that copies Patreon members into WordPress customers, by button and by webhook.

## Set up

1. Upload `kevin-kos-patreon.zip` from the latest release in **Plugins > Add New > Upload**.
2. In **Settings > Patreon Sync**, paste the creator access token from [Patreon's API keys page](https://www.patreon.com/portal/registration/register-clients). That is all a sync needs.
3. Click **Sync all members**.
4. Under **Webhook**, click **Create webhook** so new pledges and sign-ups arrive by themselves. Patreon generates the secret and the plugin saves it. The site needs a public HTTPS address.
5. Optional: fill in **Renew the access token automatically**, so syncing doesn't stop when the token expires.

## How members are matched

- By Patreon member ID, then by email. Otherwise a new account is created, with the `customer` role if WooCommerce is active and `subscriber` if not.
- New accounts use their email as the username and their Patreon name as the nickname. Older versions used `patreon_<ID>`; the next sync replaces it.
- An existing account's username, login email, name and role are never changed.
- Members whose email Patreon doesn't share are skipped and counted.
- **Pledge end date** is when the pledge was cancelled. Patreon has no such field, so it comes from the pledge history or the cancellation webhook. It is empty for active pledges.
- After a cancellation, **Tiers** keeps the last tier pledged to.

## Values other plugins can read

- User meta `_kkp_active_tiers`: array of whole-number Patreon tier IDs the member is entitled to right now. Empty or missing means none. Patreon may include its free tier, so check for specific IDs.
- Option `kkp_tiers`: array of tier ID => title for the campaign, refreshed by each full sync.

Use these for access checks, not `_kkp_tiers`, which keeps the last tier after a cancellation.

## Release a new version

Change `Version:` in `kevin-kos-patreon.php`, commit, then push a matching tag:

```bash
git tag -a v1.0.1 -m "v1.0.1" && git push origin v1.0.1
```

GitHub Actions builds the release. WordPress checks for updates about twice a day and installs it. The repository must be public, because sites download the release without logging in.

## Test

Runs in a throwaway WordPress with Patreon and GitHub mocked. Results go to `tests/result.txt`.

```bash
npx @wp-playground/cli run-blueprint --mount="$PWD:/wordpress/wp-content/plugins/kevin-kos-patreon" --blueprint=tests/blueprint.json; cat tests/result.txt
```
