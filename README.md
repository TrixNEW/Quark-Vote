# QuarkVote

Quark v6 plugin for [Minecraft Pocket Servers](https://minecraftpocket-servers.com/help/api/). Run `php -d phar.readonly=0 build.php` with PHP 8.4 and copy `build/QuarkVote.phar` into the server's plugins directory. Start Quark once to generate the plugin configuration. The plugin disables itself until you set `key` in the server's QuarkVote/config.toml. Keep the key out of the source tree. Set vote_url to your listing and restart Quark.

Players use /vote to check and claim a reward. Quark must report the player as authenticated, including on proxy setups. The quarkvote.command.vote permission defaults to everyone. Automatic checks on join are enabled by default. Set autoclaim to false for manual claims only.

Reward commands run as console in order. Keep quotes around "{username}" for names with spaces. Put the built-in give command first so a full inventory can be retried safely. QuarkVote checks its delivery message for the intended player. For custom commands, Quark can report successful dispatch even if a handler rejects its arguments. Test them before going live. Set vote_announcement to an empty string to disable broadcasts.

## Claim handling

Use one claiming server per voting key. Two dedicated workers handle HTTPS and disk access. Up to 16 checks or payouts can be active. Repeated checks for a name share one request. New checks have a five-second cooldown per session. When overloaded, players can retry with /vote.

Only a confirmed claim triggers a reward. Files in the plugin data directory are named by player UUID and contain the username.

- A .ready file means the player was unavailable after confirmation or had no room for the first give command. The next check uses the current reward configuration without claiming again.
- A .pending file protects a claim or payout in progress. If it remains after shutdown, compare its timestamp and username with provider and server logs. If the claim succeeded and no commands ran, rename it to .ready. If already paid or definitely unclaimed, remove it. For partial payouts, resolve the missing commands manually before removing it. Stop the server before changing these files.

The voting API and console commands have no shared transaction. A timeout or crash can require manual reconciliation. Never replay uncertain payouts blindly.

## Tests

Use Quark's PHP 8.4 runtime with an installed Quark source checkout. Both tests accept the checkout directory as an optional first argument and default to a sibling Quark folder.

- `php tests/run.php` simulates provider responses and checks claim recovery.
- After building, `php tests/integration.php` loads the PHAR and uses real Quark workers with simulated players and command responses.
