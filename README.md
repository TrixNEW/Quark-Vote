# QuarkVote

Quark v6 plugin for [Minecraft Pocket Servers](https://minecraftpocket-servers.com/help/api/). Install this folder under the server's plugins directory. Start Quark once to generate the plugin configuration. The plugin disables itself until you set `key` in the generated config.toml. Set vote_url to your listing and restart Quark.

Players use /vote to check and claim a reward. The quarkvote.command.vote permission defaults to everyone. Automatic checks on join are enabled by default. Set autoclaim to false for manual claims only.

Reward commands run as console in order. Keep quotes around "{username}" for names with spaces. Test commands with your installed plugins before going live. Quark can report successful dispatch even if a handler rejects its arguments. Set vote_announcement to an empty string to disable broadcasts.

## Claim handling

Use one claiming server per voting key. Two dedicated workers handle HTTPS and disk access. Up to 16 checks or payouts can be active. Repeated checks for a name share one request. New checks have a five-second cooldown per session. When overloaded, players can retry with /vote.

Only a confirmed claim triggers a reward. Files in the plugin data directory are named by player UUID and contain the username.

- A .ready file means the player was unavailable after confirmation. The next check delivers the reward without claiming again.
- A .pending file protects a claim or payout in progress. If it remains after shutdown, compare its timestamp and username with provider and server logs. If the claim succeeded and no commands ran, rename it to .ready. If already paid or definitely unclaimed, remove it. For partial payouts, resolve the missing commands manually before removing it. Stop the server before changing these files.

The voting API and console commands have no shared transaction. A timeout or crash can require manual reconciliation. Never replay uncertain payouts blindly.

## Tests

Run `php tests/run.php /path/to/Quark` with Quark's PHP 8.4 runtime and an installed Quark source checkout. The test defaults to a sibling Quark folder and simulates the HTTP responses without using a real key.
