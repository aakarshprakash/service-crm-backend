# CI/CD Deployment (cPanel)

Every push to `main` auto-deploys to the live server (`bserv5a2`, domain
`ajclimatecare.servon.co.in`) via GitHub Actions + cPanel's Git Version
Control feature. This doc is the setup procedure, so it doesn't need to be
rediscovered next time.

## How it works

1. `.github/workflows/ci-cd.yml` runs on push to `main`. It calls two cPanel
   UAPI endpoints over HTTPS (port 2083) using an API token:
   - `VersionControl/update` — pulls `main` into the cPanel-side git clone.
   - `VersionControlDeployment/create` — runs the tasks in `.cpanel.yml`.
2. `.cpanel.yml` (at repo root) runs on the server: rsyncs the repo into the
   live folder (no `--delete`, so `.env` and `storage/app/private` survive),
   then `composer install`, `migrate --force`, `app:db-check`, `optimize`.

No tests run in CI — testing is done locally before merging to `main`.

## One-time setup (already done, for reference / if redone on a new server)

1. **SSH key for cPanel → GitHub (read-only clone access)**
   - cPanel → SSH Access → Manage SSH Keys → Generate a New Key (`id_rsa`).
   - **Important:** after generating, remove the passphrase — cPanel's git
     clone runs non-interactively and can't unlock a passphrase-protected
     key (fails with `Permission denied (publickey)`):
     ```
     ssh-keygen -p -f ~/.ssh/id_rsa -N ""
     ```
     (run via cPanel's Terminal)
   - Authorize the key (SSH Access → Manage SSH Keys → Authorize).
   - Copy the public key (View/Download under **Public Keys**) → GitHub repo
     → Settings → Deploy keys → Add deploy key (read-only is enough).

2. **Clone the repo on cPanel**
   - cPanel → Git™ Version Control → Create:
     - Clone URL: `git@github.com:aakarshprakash/service-crm-backend.git`
     - Repository Path: `repositories/service-crm-backend` (outside the
       live site folder)

3. **cPanel API token**
   - cPanel → Manage API Tokens → Create → copy the token (shown once).

4. **GitHub Actions secrets** (repo → Settings → Secrets and variables →
   Actions):
   | Name | Value |
   |---|---|
   | `CPANEL_HOST` | cPanel hostname, e.g. `servon.co.in` |
   | `CPANEL_TOKEN` | token from step 3 |
   | `CPANEL_REPO_ROOT` | full clone path, e.g. `/home1/bserv5a2/repositories/service-crm-backend` |

   (The cPanel username, `bserv5a2`, is hardcoded in the workflow's `AUTH`
   line — update it there if the account changes.)

## Verifying / troubleshooting

- GitHub repo → Actions tab → watch the `deploy` job.
- If it fails, check cPanel → Git™ Version Control → the repo → **Manage**
  for the pull/deploy log, or re-run the two curl calls locally against
  `https://$HOST:2083/execute/...` with the token to see the raw UAPI error.
- To deploy manually without pushing: cPanel → Git™ Version Control → the
  repo → Manage → Update from Remote, then Deploy HEAD Commit.
