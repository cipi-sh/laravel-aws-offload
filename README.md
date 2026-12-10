# Offload a Laravel app's heavy routes to AWS Lambda, with Cipi

A demo of **Cipi Serverless in offload mode**: a Laravel 13 app stays on its [Cipi](https://cipi.sh) server on **EC2**, under nginx and PHP-FPM, and only its heaviest routes run on **AWS Lambda** (with [Bref](https://bref.sh)): PDF invoices, CSV exports, long reports and bursts of payment webhooks. No DNS change, no CloudFront. One `git push` deploys the release on the server and on Lambda, and one command sends the routes back.

This repository is the app *and* the runbook: from a blank AWS account to the first offloaded route, how to use every part of Cipi Serverless day to day, and how to turn every resource off again when the test is over.

- Guide on cipi.sh: [Offload PDF and export routes of a Laravel app to AWS Lambda](https://cipi.sh/guides/laravel-lambda-offload-routes)
- Prepared following: [Make a Laravel app ready for AWS Lambda](https://cipi.sh/guides/laravel-app-ready-for-lambda)
- Docs: [Lambda (serverless)](https://cipi.sh/docs/serverless) · [AWS: SES and S3](https://cipi.sh/docs/aws) · [cipi.yml](https://cipi.sh/docs/yml)
- Sister demo, **primary mode** (the whole app on Lambda behind CloudFront): [cipi-sh/laravel-aws-lambda](https://github.com/cipi-sh/laravel-aws-lambda)

> [!NOTE]
> Throughout this README the Cipi app is **`billing`**, its domain **`billing.example.com`**, its mail domain **`example.com`** and the region **`eu-south-1`** (Milan). Replace them with yours, in the commands and in [`cipi.yml`](cipi.yml).

## Contents

1. [What you build](#what-you-build)
2. [What the demo app shows](#what-the-demo-app-shows)
3. [Pros and cons of Cipi in offload mode](#pros-and-cons-of-cipi-in-offload-mode)
4. [Before you start](#before-you-start)
5. [Step by step, from installing Cipi to the first offloaded route](#step-by-step-from-installing-cipi-to-the-first-offloaded-route)
6. [Using Cipi Serverless day to day](#using-cipi-serverless-day-to-day)
7. [cipi.yml: what turns on what](#cipiyml-what-turns-on-what)
8. [RDS, SQS, ElastiCache](#rds-sqs-elasticache)
9. [Turn it all off](#turn-it-all-off)
10. [Costs](#costs)
11. [Troubleshooting](#troubleshooting)
12. [Run it locally](#run-it-locally) · [Repository layout](#repository-layout)

## What you build

```text
visitor ──► nginx on the Cipi server (EC2, billing.example.com, Let's Encrypt)
              ├── /pdf/  /exports/  /webhooks/ ──► cipi-lambda-proxy ──► Lambda API ──► cipi-billing-web:live
              │                                    (unix socket,       (invoke-only     (Bref, PHP 8.5, 2048 MB,
              │                                     on the server)      IAM user)        120 s, 10 at once)
              └── everything else ──► PHP-FPM, as before                                     │
                                                                                             │ private /26 in
                                                                                             ▼ the server's VPC
                           EC2: MariaDB · Valkey · queue worker · scheduler  ◄──── on its private address
                           SES (mail as example.com) · S3 bucket cipi-billing-… (PDFs, exports)
                           SSM Parameter Store /cipi/billing/* (the .env, encrypted)
```

- **nginx stays the front door.** Each Lambda prefix gets a `location` that hands the request to a small proxy on the server. The proxy turns it into the event Bref reads and invokes the function through the Lambda API, with a key that may only invoke this server's functions. Every header reaches the app (`Authorization` and the app's basic auth included), and the app sees the real host and address.
- **Lambda gives each request an instance of its own.** A month-end batch of PDFs or a storm of webhooks scales out on Lambda, up to the concurrency you allow, and never fills the server's PHP-FPM pool. Past the cap, the proxy answers `503` with `Retry-After: 1`.
- **The server keeps the state.** MariaDB, Valkey, the queue worker and the scheduler stay on EC2. The function reaches them on the server's private address.

## What the demo app shows

| On the page | Served by | What it proves |
| --- | --- | --- |
| The dashboard, `/runtime` and the `X-Cipi-Runtime` header | The server | Everything outside the three prefixes stays on nginx and PHP-FPM |
| `/pdf/runtime` | Lambda | The same code, under a Lambda prefix: function, version (alias `live`), instance, **cold start** |
| **PDF** and **30-page PDF** links | Lambda (`/pdf/`) | Signed URLs made on the server, checked on Lambda with the same `APP_KEY` (Cipi moved it to SSM). Dompdf renders on the function's CPU, writes to S3 and redirects to a signed S3 URL (Lambda answers carry ~6 MB at most). *Last PDFs* shows where, how long, how much memory |
| `/exports/invoices.csv` | Lambda (`/exports/`) | An export written to the app's bucket, read through a signed link |
| `/exports/heavy?seconds=40` | Lambda (`/exports/`) | **40 seconds** of CPU: impossible behind API Gateway (28 s), fine in offload mode (timeout 120 s here, 900 s at most) |
| `demo:webhook-storm` | Lambda (`/webhooks/`) | A burst of signed webhooks: HMAC checked on Lambda (the raw body and every header arrive intact), idempotent per event id, how many instances answered, the `503`s of the concurrency cap |
| *Processed by the worker*, invoices turning **paid** | The server's queue worker | Jobs dispatched on Lambda run on the server |
| **Email** form | The server's worker, through SES | The worker attaches the PDF Lambda left in S3 and sends it with the app's own SES identity |
| `sudo cipi serverless run billing -- demo:whereami` | The `cipi-billing-artisan` function | Artisan on Lambda, next to `sudo cipi app artisan billing demo:whereami` on the server |

## Pros and cons of Cipi in offload mode

### Pros

| | |
| --- | --- |
| **No DNS change, nothing else moves** | The domain, the certificate, nginx and every other route stay where they are. Turning it on adds a few `location` blocks, checked with `nginx -t`. Turning it off removes them. |
| **Long requests** | Up to **15 minutes** per request (`timeout`, up to 900 s) and up to 10 GB of memory: exports, imports and reports that API Gateway (28 s) would cut off. |
| **CPU isolation** | A PDF, an export or an image resize takes the CPU of a function instance, not of the server. A burst of them no longer slows every other page. |
| **Bursts with a ceiling** | Lambda scales out to `concurrency`, then the proxy answers `503` with `Retry-After`. Webhook providers retry. The server's PHP-FPM pool is never the bottleneck. |
| **The request arrives as sent** | The proxy invokes through the Lambda API, so `Authorization` (bearer tokens, the app's basic auth, which nginx checks first) and every other header reach the app. Binary answers (a PDF) come back byte for byte. |
| **Route by route** | `routes: [/pdf/, /exports/, /webhooks/]`: add a prefix, or send one back to nginx, by editing one line of [`cipi.yml`](cipi.yml). Up to 10 prefixes. |
| **One deploy, two targets** | A push deploys on the server. Once the release passes its health check there, Cipi packages it, checks it on the function and only then moves the alias `live`. A rollback moves Lambda back at once. |
| **One `.env`, no keys to paste** | Values go to SSM Parameter Store (SecureString), `127.0.0.1` becomes the server's private address, the log goes to CloudWatch. The function's role has the app's SES and S3. |
| **Least privilege** | The proxy's IAM user may only invoke this server's functions, its key is root's, its socket only nginx can open. The functions run with a role of their own, under your `cipi-app-boundary`. |
| **Cheap to try** | No API Gateway, no CloudFront, no certificate. Lambda bills per request and per GB-second, often inside its monthly free tier for a demo. With `--nat=instance` the way out costs nothing. |
| **A step towards primary** | Learn how the app behaves on Lambda with one route and real traffic, then [move the whole app](https://github.com/cipi-sh/laravel-aws-lambda) if you want. |
| **Every interface, no lock-in** | Shell, panel, REST API, PHP SDK, `cipi-cli`, MCP; every change in the audit ledger. `sudo cipi serverless eject billing` writes a plain Bref `serverless.yml`. |

### Cons and limits

| | |
| --- | --- |
| **The server is still on the path** | Every request enters through its nginx, its bandwidth and its uptime. If the server is down, the Lambda routes are down too. |
| **One more hop** | nginx → local proxy → Lambda Invoke API → function: a few tens of milliseconds more than PHP-FPM, plus a cold start when a new instance starts. Fine for a PDF, wasteful for a tiny JSON route. |
| **Payload limits** | About 4 MB per request (`413` above) and about 6 MB per answer. Large files go through S3 with signed URLs, as this demo does. No streamed answers. |
| **The concurrency quota** | New AWS accounts often have 10 concurrent executions in all: you meet `503` sooner than you expect. Ask AWS for more (Service Quotas → Lambda). |
| **Code changes on those routes** | No writes to the local disk (only `/tmp`, per instance), sessions and cache in a shared store, no dev dependencies at runtime, no Chromium in the function (Browsershot: use Dompdf/mPDF, a Lambda layer that brings Chromium, or keep that route on the server). |
| **Database connections** | Each instance opens its own: `concurrency` caps them. RDS and RDS Proxy are not available from Cipi yet ([below](#rds-sqs-elasticache)). |
| **EC2 and Laravel only, one zone** | The functions live in a `/26` of the server's VPC and availability zone. Symfony and WordPress stay on the server. |
| **The way out** | With `--nat=instance` (the default) the functions reach the internet (Stripe, S3, SES) through the server. `--nat=gateway` avoids that and is billed by the hour. |
| **Three places to look** | CloudWatch (`sudo cipi serverless logs`), the proxy (`journalctl -u cipi-lambda-proxy`), and the server's own logs. |
| **A new feature** | Try it on a throwaway AWS account first. That is what this demo is for. |

### Offload or primary?

| | Offload (this repository) | [Primary](https://github.com/cipi-sh/laravel-aws-lambda) |
| --- | --- | --- |
| What runs on Lambda | Only the prefixes in `routes` | Everything, except `routes_vps` |
| Who receives the request | nginx on the server, then a local proxy | CloudFront, then API Gateway |
| Longest request | Up to 15 minutes | 28 s |
| DNS change | None | Yes, at the cutover |
| Static files | nginx, as before | S3 through CloudFront |
| App basic auth | Kept: nginx checks it | Not available |
| If the server is down | Everything fails | Static files still load; pages fail (database) |
| Going back | `sudo cipi serverless disable` | `failback` + DNS |
| Extra AWS services | None | API Gateway, CloudFront, ACM |

## Before you start

- An **AWS account** where you can create EC2 instances and IAM policies. A throwaway account or an AWS Organizations sandbox is ideal: [Turn it all off](#turn-it-all-off) removes everything.
- A **region** where Bref publishes its PHP layers (all the main ones do). The functions, SES and the bucket live in the server's region.
- A **domain** whose DNS you can edit: an `A` record for the app and three `CNAME` records for SES's DKIM.
- On your laptop: an SSH key, `git`, and `jq` + the AWS CLI if you want to run [`scripts/aws-leftovers.sh`](scripts/aws-leftovers.sh).
- Your own copy of this repository: fork it (or push it to a repository of yours), because the Cipi server deploys from Git.
- **A `composer.lock`.** This repository doesn't carry one yet: in your copy, run `composer update` once (PHP 8.3 or later), then commit and push `composer.lock`, so the server installs exactly what you tested and `doctor` finds Bref in it. Each CI run also keeps the lock it resolved as the `composer-lock` artifact (Actions → the run → Artifacts).

## Step by step, from installing Cipi to the first offloaded route

### 1. Launch the EC2 instance

In **EC2 → Launch instance** ([the full walkthrough](https://cipi.sh/guides/cipi-aws-ec2)):

| Setting | Choose |
| --- | --- |
| AMI | **Ubuntu Server 24.04 LTS** (or 26.04 LTS), from Canonical |
| Instance type | 2 GB of RAM or more: `t4g.small` (Graviton, arm64) or `t3.small` (x86). Cipi picks Bref's layer for the server's architecture |
| Storage | 30 GB gp3 |
| Network | A public subnet of the default VPC, **Auto-assign public IP** on |
| Security group | Inbound 22 (your IP), 80 and 443 (anywhere, IPv4 and IPv6) |

Then **Elastic IPs → Allocate → Associate** it with the instance, and point **`billing.example.com`** at it with an `A` record.

### 2. Install Cipi

```bash
ssh -i ~/Downloads/my-key.pem ubuntu@203.0.113.10
sudo -i
wget -O - https://cipi.sh/setup.sh | bash
```

Paste your **public** SSH key when the installer asks, and keep the credentials it prints. From now on you log in as `cipi`:

```bash
ssh cipi@203.0.113.10
sudo cipi status
sudo cipi php install 8.5          # if it is not installed yet: Bref ships layers for 8.2–8.5
```

### 3. Give the server an IAM role (no access keys)

```bash
sudo cipi aws policy
```

It prints three JSON documents, with your account and region filled in. In the **IAM console**:

1. **Policies → Create policy → JSON**: the first document, named **`cipi-app-boundary`**. The most any app of this server can ever do.
2. **Policies → Create policy → JSON**: the second, named **`cipi-server`**. What Cipi itself may do.
3. **Policies → Create policy → JSON**: the third, named **`cipi-server-lambda`**. Its statements whose `Sid` starts with `Primary` are for primary mode only (CloudFront, API Gateway, ACM): offload mode doesn't need them, you may leave them out.
4. **Roles → Create role → AWS service: EC2**: attach `cipi-server` and `cipi-server-lambda`, name the role **`cipi-server`**.
5. **EC2 → the instance → Actions → Security → Modify IAM role**: choose `cipi-server`.

Back on the server:

```bash
sudo cipi aws install              # checks the role, installs the AWS CLI, adds the metadata guard
sudo cipi aws status               # the account, the role, "only root may use it"
```

### 4. Set up Lambda on the server

```bash
sudo cipi serverless setup         # --nat=gateway for a NAT gateway (billed by the hour)
sudo cipi serverless status
```

`setup` creates, in the server's VPC and availability zone: a private `/26` subnet for the functions, two security groups, the functions' way out to the internet (through the server by default), a bucket `cipi-lambda-…` for the packages, an IAM user that may only invoke this server's functions (its key in `/etc/cipi-lambda/credentials`, root's), and **the proxy**: a systemd service that runs as a user of its own and listens on a Unix socket only nginx can reach. Run it again at any time: it puts back what is missing.

### 5. Create the app, deploy it, add demo data

```bash
sudo cipi git github-token ghp_xxx           # optional: Cipi adds the deploy key and the webhook for you
sudo cipi app create --user=billing --domain=billing.example.com \
    --repository=git@github.com:YOU/laravel-aws-offload.git --branch=main --php=8.5
sudo cipi deploy billing --key               # no token? add this key to the repository, read-only
sudo cipi deploy billing
sudo cipi ssl install billing
sudo cipi app artisan billing demo:seed      # 10 customers, 40 invoices (no Faker: deploys are --no-dev)
```

Open `https://billing.example.com`: the dashboard lists the invoices. The PDF links already work, rendered **on the server**: the routes are the same code, and nginx serves them until Lambda takes them.

### 6. Make the environment Lambda-ready

The code of this repository is ready already ([what changed and where](#repository-layout)). The `.env` is the server's, so set the stores both sides can reach, and the webhook secret:

```bash
sudo cipi app env billing --get=REDIS_PORT                  # the app's Valkey; leave REDIS_HOST=127.0.0.1
sudo cipi app env billing --set=SESSION_DRIVER=redis
sudo cipi app env billing --set=CACHE_STORE=redis
sudo cipi app env billing --set=QUEUE_CONNECTION=redis
sudo cipi app env billing --set=APP_MAINTENANCE_DRIVER=cache
sudo cipi app env billing --set=APP_MAINTENANCE_STORE=redis
sudo cipi app env billing --set=WEBHOOK_SECRET=$(openssl rand -hex 32)
sudo cipi app env billing --set=MAIL_FROM_ADDRESS=billing@example.com
sudo cipi worker restart billing
```

Leave `127.0.0.1` in `DB_HOST` and `REDIS_HOST`: on Lambda, Cipi writes the server's private address in its place. Then ask the doctor:

```bash
sudo cipi serverless doctor billing
```

Expect a ✓ for Bref, Laravel, the PHP layer, the database, sessions and cache, and the size of `vendor/`. In offload mode a session on `file` would only be a warning (a webhook needs no session); here they're on Valkey anyway. Files on S3 come with the next step.

### 7. Turn on SES, S3 and Lambda with cipi.yml

Edit [`cipi.yml`](cipi.yml): put your domain in `health.url` and `aws.mail.domain`. Commit, push, let the webhook deploy (or `sudo cipi deploy billing`). Then:

```bash
sudo cipi yml plan billing
```

It lists every change and every blocker: the worker, the scheduler and the health check, then

```text
AWS SES: send mail as example.com
AWS S3: attach a bucket
Lambda: offload (on), routes /pdf/, /exports/, /webhooks/, 2048 MB, 120 s, concurrency 10
```

A blocker names what is missing: AWS not set up on the server, a domain that is not the app's, an `env.required` key such as `WEBHOOK_SECRET` not in the `.env`. Nothing has changed yet. Apply it, and let every deploy apply it from now on:

```bash
sudo cipi yml apply billing
sudo cipi yml auto billing on
```

The apply, in this order:

1. **SES**: creates the identity of `example.com` with Easy DKIM, the app's IAM user `cipi-billing`, and writes `MAIL_MAILER=ses` and the app's key in the `.env`.
2. **S3**: creates the bucket `cipi-billing-…` (versioning, ACLs off, HTTPS only, all private) and writes `FILESYSTEM_DISK=s3` and `AWS_BUCKET`.
3. **Lambda**: creates the role `cipi-billing-lambda` and the function `cipi-billing-web`, packages the live release, moves the `.env` to SSM, checks the function on `/up`, publishes a version on `live`, and **only then** adds the three `location` blocks to nginx, checks it with `nginx -t` and reloads it. If anything fails before that, the routes stay on the server.

Deploy once more, so that the server's cached config reads the new `.env` (and the function gets it too):

```bash
sudo cipi deploy billing
```

### 8. Add the DKIM records

```bash
sudo cipi aws mail billing           # the 3 DKIM CNAME records, verification, the SES sandbox
```

Add them at your DNS (on Cloudflare, DNS only). SES verifies the domain within minutes to hours.

> [!IMPORTANT]
> **The SES sandbox.** A new AWS account sends only to addresses verified in SES, 200 a day. To try the Email form, verify your own address in the SES console (Identities → Create identity → Email address), or request production access.

### 9. Watch it work

```bash
curl -sI https://billing.example.com/runtime     | grep -i x-cipi-runtime   # server; host=…; release=…
curl -s  https://billing.example.com/pdf/runtime | jq                       # "where": "lambda", "cold_start": true
curl -s  https://billing.example.com/pdf/runtime | jq .cold_start           # false: the same instance, warm
```

On the dashboard:

- click **PDF** on an invoice: a `302` from Lambda to a signed S3 URL. **Last PDFs** says `lambda v… · instance · cold · ms · 2048 MB`. Click **30-page PDF** for a heavier render;
- click **/exports/heavy?seconds=40**: 40 seconds of CPU on the function, while the server stays idle (`uptime` on the server);
- **Email** an invoice to an address verified in SES: the worker attaches the PDF from S3.

Then a storm of webhooks, from the server to its own public URL (so through nginx and the proxy, like a provider's):

```bash
sudo cipi app artisan billing demo:webhook-storm --url=https://billing.example.com/webhooks/payments --count=200 --concurrency=50
```

```text
 +--------+---------+
 | status | answers |
 +--------+---------+
 | 202    | 187     |
 | 503    | 23      |
 +--------+---------+
4.8 s · 10 Lambda instance(s) answered · 10 cold start(s) · 10 duplicate(s) recognised
503: the function was at its concurrency (serverless.web.concurrency). Providers retry after Retry-After.
```

(Your numbers will differ.) The invoices turn **paid** as the server's worker processes the events. What each side saw:

```bash
sudo cipi serverless logs billing --since=10m                    # the app's log, PHP's errors, duration and memory
sudo journalctl -u cipi-lambda-proxy --since "10 min ago"         # one line per forwarded request: status, duration
sudo cipi serverless status billing                              # live version, release, routes, concurrency
```

Use the durations and memory in the logs to set `memory`, `timeout` and `concurrency` right.

## Using Cipi Serverless day to day

### Deploy, roll back, check

```bash
git push                                         # the webhook deploys: server first, then Lambda
sudo cipi deploy billing                         # the same, by hand
sudo cipi serverless status billing              # live version, the release it came from, in sync?
sudo cipi deploy billing --rollback              # server and alias back, in a second
sudo cipi serverless deploy billing              # retry only the Lambda part (it says why it failed)
sudo cipi serverless deploy billing --force      # publish again a release that already has a version
```

A deploy whose Lambda part fails **ends with an error**: the release is live on the server, the routes keep the version they had, and the urgent notification `serverless_deploy_fail` says why.

### Move routes in and out

Edit `serverless.offload.routes` in [`cipi.yml`](cipi.yml) and push:

```yaml
  offload:
    routes: [/pdf/, /webhooks/]        # /exports/ back on nginx at the next apply
```

A route is a **prefix** that starts and ends with `/` (`/pdf/` covers `/pdf/invoices/42`), not `/` alone, up to 10. A prefix already used by a proxy, a redirect or a static route of the app is refused. `sudo cipi serverless enable billing --routes=/pdf/,/webhooks/` does the same from the shell, but with a `serverless:` key in the file, **the file wins** at the next apply.

### Change the environment

```bash
sudo cipi app env billing --set=DEMO_HEAVY_MAX_SECONDS=60
sudo cipi app artisan billing config:cache       # the server
sudo cipi serverless env sync billing            # Lambda: SSM, then a new version that reads it
```

Only the parameters that changed are written again. `doctor` warns when the `.env` changed since the last sync.

### Logs, artisan, the doctor

```bash
sudo cipi serverless logs billing --since=30m --follow
sudo cipi serverless run billing -- demo:whereami          # artisan on Lambda (cipi-billing-artisan, 15 min max)
sudo cipi app artisan billing demo:whereami                # the same command, on the server
sudo cipi serverless doctor billing --json                 # for scripts
```

Migrations don't need Lambda: they run on the server at each deploy, against the same database.

### Tune it

```yaml
serverless:
  mode: offload
  web:
    memory: 3008         # more CPU for Dompdf (1769 MB = 1 vCPU), up to 10240
    timeout: 300         # up to 900; nginx waits 15 s more
    concurrency: 25      # raise it with the account's Lambda quota, and mind MariaDB's max_connections
  offload:
    routes: [/pdf/, /exports/, /webhooks/]
```

When the account's concurrency quota is too low to reserve it, Cipi runs the function without a reserved cap and `status` says so.

### From the panel, the API, the CLI, the SDK

- **Web panel**: **Server → Lambda** (subnet, way out, proxy, ports, apps); **App → Lambda** turns offload on, edits routes and settings, shows the live version, deploys, syncs the environment, runs the doctor, reads the logs, shows the `serverless.yml` of `eject`, and turns it off.
- **REST API** (tokens with `serverless-view` / `serverless-manage`):

  ```bash
  curl -s -H "Authorization: Bearer $CIPI_TOKEN" https://api.your-cipi-server.example/api/apps/billing/serverless | jq '.data | {mode, routes, alias_version, in_sync}'
  curl -s -X POST -H "Authorization: Bearer $CIPI_TOKEN" https://api.your-cipi-server.example/api/apps/billing/serverless/env/sync
  ```

- **cipi-cli**, from your laptop: `cipi-cli serverless enable billing --mode=offload --routes=/pdf/,/exports/ --memory=2048 --timeout=120`, `cipi-cli serverless logs billing --since=30m`, and `cipi-cli serverless doctor billing`, which exits with 1 when something fails: a gate for CI.
- **PHP SDK**: `$cipi->jobs()->wait($cipi->serverless()->enableOffload('billing', ['/pdf/', '/exports/'], memory: 2048, timeout: 120))`.
- **MCP**: the `Serverless` tool gives an AI assistant status, doctor and logs (`serverless-view`), deploy and the environment (`serverless-manage`).

`run` and `uninstall` exist only at the server's shell. Every change, from any of them, is in the audit ledger: `sudo cipi audit --days=1`.

### Leave Cipi, keep the function

```bash
sudo cipi serverless eject billing > serverless.yml
```

A `serverless.yml` for plain Bref, with the same function, memory, timeout, subnet, security group and environment (secrets as `bref-ssm:/cipi/billing/…` references). Nothing changes on AWS.

## cipi.yml: what turns on what

| Key in [`cipi.yml`](cipi.yml) | Turns on | Same as |
| --- | --- | --- |
| `aws.mail.domain: example.com` | An SES identity (Easy DKIM), the app's IAM user, `MAIL_MAILER=ses` | `sudo cipi aws mail billing on --domain=example.com` |
| `aws.storage: true` | A private bucket of the app's own, `FILESYSTEM_DISK=s3` | `sudo cipi aws storage billing on` |
| `serverless.mode: offload` + `offload.routes` | Role, functions, SSM parameters, the nginx `location` blocks | `sudo cipi serverless enable billing --mode=offload --routes=/pdf/,/exports/,/webhooks/` |
| `serverless.web.*` | Memory, timeout, concurrency | `--memory`, `--timeout`, `--concurrency` |
| `workers.queues`, `schedule`, `health` | The worker, the cron, the health check of each deploy (and of each release on Lambda) | `sudo cipi worker`, `sudo cipi health set` |
| `env.required` | Nothing: the plan blocks while a key is missing from the `.env` | — |

- **Without an `aws:` or `serverless:` key, the file changes nothing.** With one, the file decides: what it leaves out under `aws:` is turned off (detached, never deleted), and `serverless: false` turns Lambda off.
- Check the file before you push, with the very parser the server runs: [`scripts/validate-cipi-yml.sh`](scripts/validate-cipi-yml.sh) (CI runs it on every pull request). `sudo cipi yml plan billing` adds what only the server knows: AWS set up, the app's domains, prefixes already used by a proxy or a redirect.

## RDS, SQS, ElastiCache

`cipi.yml` turns on **SES** (`aws.mail`), **S3** (`aws.storage`) and **Lambda** (`serverless`). The names `aws.database` (RDS), `aws.cache` (ElastiCache) and `aws.queues` (SQS) are reserved for the next phases of [RFC 0001](https://github.com/cipi-sh/cipi/blob/master/rfcs/0001-aws-resources-and-lambda.md), and the validator refuses them today:

```text
✗ aws.database: not available yet — this Cipi wires aws.mail (SES) and aws.storage (S3)
```

So this demo keeps the state on the server, which is how Cipi Serverless is designed to start: the function reaches MariaDB and Valkey on the server's private address, through forwarding sockets, and the jobs it dispatches land in Valkey, where the server's worker runs them. What it means in practice:

- **Database connections** are the limit to watch: keep `concurrency` under what MariaDB allows (`max_connections`, 151 by default), with room for PHP-FPM and the workers. A webhook storm opens up to `concurrency` connections at once.
- **Queues**: `QUEUE_CONNECTION=redis`, two workers from `workers.queues`. Horizon works too.
- **Cache and sessions**: the app's Valkey ([isolated per app](https://cipi.sh/guides/laravel-valkey-cache-sessions) if you like: `sudo cipi valkey isolate billing`).

When those keys land, the RFC's schema adds them next to what is here (with SQS, `serverless.queues` would also let Lambda run the queue workers). Until then, an RDS instance you create yourself in the server's VPC works as any external database: point `DB_*` at it with `sudo cipi app env`, and allow the functions' security group (`cipi-lambda-…`) in its security group. Cipi then neither creates, migrates nor deletes it: it is yours to turn off.

## Turn it all off

Follow the order: each step undoes what the one before it relies on. What is billed while it exists is marked 💲.

### 1. Lambda off for the app 💲

```bash
sudo cipi serverless disable billing
```

Sends the routes back to nginx first, then deletes the functions `cipi-billing-web` and `cipi-billing-artisan`, their log groups, the role `cipi-billing-lambda` and the parameters `/cipi/billing/*`. The app keeps running on the server, as before, PDFs included.

The `cipi.yml` way: `serverless: false`, commit, deploy (with auto-apply on).

### 2. SES and S3 detached, then deleted 💲

```bash
sudo cipi aws mail billing off                   # the app's earlier mail settings come back
sudo cipi aws storage billing off                # back to the server's disk
```

The `cipi.yml` way: an empty `aws:` key (every service it leaves out is turned off):

```yaml
aws:
serverless: false
```

Turning off **never deletes**. Deleting is for the server's shell only:

```bash
# Empty the bucket first, old versions included: S3 console → cipi-billing-… → Empty
sudo cipi aws storage billing destroy --confirm=billing
sudo cipi aws mail billing destroy --confirm=billing
```

The app's IAM user `cipi-billing` is deleted with the last resource it had.

### 3. Lambda off the server 💲

```bash
sudo cipi serverless uninstall
```

Removes what `setup` made: the proxy, the forwarding sockets, the firewall rules, the bucket `cipi-lambda-…`, the invoke-only user, the NAT (instance route or gateway), the security groups and the subnet. Lambda keeps the network interfaces of deleted functions for up to about 20 minutes: if a step stops there, `uninstall` says so. Run it again later.

### 4. AWS off the server

```bash
sudo cipi aws uninstall                          # the metadata guard and the server's AWS settings
```

### 5. The AWS console 💲

1. **EC2 → the instance → Actions → Security → Modify IAM role**: none. Then **IAM → Roles**: delete `cipi-server`. **IAM → Policies**: delete `cipi-server-lambda`, `cipi-server`, `cipi-app-boundary`.
2. **EC2 → Instances**: terminate the instance (its root EBS volume goes with it, unless you changed *Delete on termination*).
3. **EC2 → Elastic IPs**: release the address. **An Elastic IP left unattached is billed by the hour.**
4. **EC2 → Snapshots / Volumes**: delete any you made.
5. **SES**: delete the email address identities you verified by hand for the sandbox.
6. **Your DNS**: delete the DKIM `CNAME` records and the app's records.

### 6. Check that nothing is left

```bash
./scripts/aws-leftovers.sh eu-south-1
```

Read-only. It lists, in the server's region (and in `us-east-1`, for primary mode's CloudFront and certificates), what Cipi's `aws` and `serverless` commands create: instances with the `cipi-server` role, unattached Elastic IPs and volumes, NAT gateways, subnets, security groups, Lambda's network interfaces, functions, log groups, SSM parameters, `cipi-*` buckets, SES identities, IAM users, roles and policies. It exits with 0 when nothing is left. Check **Billing → Bills** the next day too.

## Costs

AWS bills your account directly; Cipi charges nothing.

| Kind | What | While the demo is idle |
| --- | --- | --- |
| Fixed | The EC2 instance, its EBS disk, the Elastic IP (also when unattached) | Billed |
| Fixed, if chosen | A NAT gateway (`--nat=gateway`): hourly and per GB | Billed |
| Per use | Lambda (requests, GB-seconds), S3, SES, CloudWatch Logs (kept 14 days) | A few cents, often inside the free tier |
| Free | SSM standard parameters | — |

No API Gateway, CloudFront or certificate: offload mode doesn't create them.

## Troubleshooting

| What you see | What to do |
| --- | --- |
| `yml plan` blocks: AWS is not set up | `sudo cipi aws install`, after attaching the role (step 3) |
| `yml plan` blocks on `WEBHOOK_SECRET` | `env.required`: set it (step 6) |
| `enable` says Bref is missing, or has no layer for the app's PHP | The release must have `bref/bref` 3 in `composer.lock`: deploy this repository again. `app.php` must be 8.2–8.5 |
| A Lambda route answers `502` | `sudo cipi serverless logs billing --since=15m`: the function failed. Often a class from a dev dependency, or a write outside `/tmp`. `sudo journalctl -u cipi-lambda-proxy` says what the proxy saw |
| A Lambda route answers `503` | The function is at its concurrency: raise `concurrency`, or the account's quota |
| A Lambda route answers `413` | The body is over about 4 MB: upload to S3 with a signed URL instead |
| A PDF link answers `403` | The link expired (1 hour), or the function has another `APP_KEY`: `sudo cipi serverless env sync billing` |
| `/webhooks/payments` answers `401` | The sender and the app don't share `WEBHOOK_SECRET`, or the function didn't read the new one yet: `sudo cipi serverless env sync billing` |
| "The PDF could not be written to the 'local' disk" | On Lambda the disk must be S3: `aws.storage` in `cipi.yml`, then `sudo cipi deploy billing` |
| The Email job stays `queued` | The worker: `sudo cipi worker restart billing`, and `QUEUE_CONNECTION=redis`. `failed` with *Email address is not verified*: the SES sandbox |
| The function cannot reach the database | `sudo cipi serverless status` lists the open ports. After changing `DB_*` or `REDIS_*`: `sudo cipi serverless env sync billing` |
| A call to S3 or SES times out on Lambda | With `--nat=instance` the server must be up: `sudo cipi serverless setup` puts the route back |
| `uninstall` stops at the subnet or a security group | Lambda still holds network interfaces of deleted functions: run it again in about 20 minutes |

More in the [docs' troubleshooting](https://cipi.sh/docs/serverless#troubleshooting) and the [guide's](https://cipi.sh/guides/laravel-lambda-offload-routes#troubleshooting).

## Run it locally

```bash
composer run setup              # composer install, .env, key, SQLite, migrations, npm build
php artisan demo:seed
php artisan serve
php artisan queue:work          # the webhook and mail jobs (MAIL_MAILER=log writes mail to storage/logs)
```

Locally every route runs in the same PHP: it is the code path the server runs before `enable`. To try the webhooks, set `WEBHOOK_SECRET` in `.env`, then `php artisan demo:webhook-storm --url=http://127.0.0.1:8000/webhooks/payments --count=20 --concurrency=1` (`artisan serve` answers one request at a time). The tests: `php artisan test`.

## Repository layout

What makes these routes Lambda-ready, file by file ([the checklist](https://cipi.sh/guides/laravel-app-ready-for-lambda#checklist)):

| File | What it does for Lambda |
| --- | --- |
| [`composer.json`](composer.json) | `bref/bref` 3, `bref/laravel-bridge`, `bref/secrets-loader`; `aws/aws-sdk-php` (SES), `league/flysystem-aws-s3-v3` (S3), `barryvdh/laravel-dompdf` (PDFs in PHP: no Chromium needed) |
| [`cipi.yml`](cipi.yml) | Workers, scheduler, health check, SES, S3, Lambda in offload mode for `/pdf/`, `/exports/`, `/webhooks/` |
| [`routes/web.php`](routes/web.php) | Which routes sit under the Lambda prefixes, and which stay on the server |
| [`app/Support/InvoicePdf.php`](app/Support/InvoicePdf.php), [`app/Http/Controllers/PdfController.php`](app/Http/Controllers/PdfController.php) | Render on the function, write to S3, redirect to a signed S3 URL (answers over ~6 MB can't come back from Lambda) |
| [`app/Http/Controllers/ExportController.php`](app/Http/Controllers/ExportController.php) | A CSV export to S3, and a 40-second report beyond API Gateway's 28 s |
| [`app/Http/Controllers/WebhookController.php`](app/Http/Controllers/WebhookController.php), [`app/Jobs/ProcessPaymentEvent.php`](app/Jobs/ProcessPaymentEvent.php) | HMAC on the raw body, idempotent per event, the work queued for the server |
| [`app/Console/Commands/WebhookStorm.php`](app/Console/Commands/WebhookStorm.php) | A burst of signed webhooks, with the instances, cold starts and `503`s it met |
| [`app/Jobs/EmailInvoice.php`](app/Jobs/EmailInvoice.php), [`app/Mail/InvoiceMail.php`](app/Mail/InvoiceMail.php) | The worker attaches the PDF from S3 and sends it through SES |
| [`app/Support/Runtime.php`](app/Support/Runtime.php), [`app/Http/Middleware/AddRuntimeHeader.php`](app/Http/Middleware/AddRuntimeHeader.php) | Where a request runs: Lambda's variables, `/tmp` per instance, the `X-Cipi-Runtime` header |
| [`app/Console/Commands/SeedDemo.php`](app/Console/Commands/SeedDemo.php) | Demo data without Faker, which deploys don't install |
| [`scripts/validate-cipi-yml.sh`](scripts/validate-cipi-yml.sh) | `cipi.yml` checked with Cipi's own parser |
| [`scripts/aws-leftovers.sh`](scripts/aws-leftovers.sh) | What is still on the AWS account after the teardown (read-only) |

## License

MIT. Cipi is open source: [github.com/cipi-sh/cipi](https://github.com/cipi-sh/cipi) · [cipi.sh](https://cipi.sh)
