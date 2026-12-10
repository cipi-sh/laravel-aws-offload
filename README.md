# Offload a Laravel app's heavy routes to AWS Lambda, with Cipi

A demo of **Cipi Serverless in offload mode**: a Laravel 13 app stays on its [Cipi](https://cipi.sh) server on **EC2**, under nginx and PHP-FPM, and only its heaviest routes run on **AWS Lambda** (with [Bref](https://bref.sh)): PDF invoices, CSV exports, long reports and bursts of payment webhooks. No DNS change, no CloudFront. One `git push` deploys the release on the server and on Lambda, and one command sends the routes back. The app's database, cache, sessions and jobs move off the server to **Amazon RDS**, **ElastiCache for Valkey** and **SQS**, turned on by the same [`cipi.yml`](cipi.yml) as Lambda, SES and S3.

This repository is the app *and* the runbook: from a blank AWS account to the first offloaded route, how to use every part of Cipi Serverless day to day, and how to turn every resource off again when the test is over.

- Guide on cipi.sh: [Offload PDF and export routes of a Laravel app to AWS Lambda](https://cipi.sh/guides/laravel-lambda-offload-routes)
- Prepared following: [Make a Laravel app ready for AWS Lambda](https://cipi.sh/guides/laravel-app-ready-for-lambda)
- The state on AWS: [Move a Laravel app's database, cache and jobs to AWS (RDS, ElastiCache, SQS)](https://cipi.sh/guides/laravel-rds-elasticache-sqs)
- Docs: [Lambda (serverless)](https://cipi.sh/docs/serverless) · [AWS: SES, S3, RDS, ElastiCache, SQS](https://cipi.sh/docs/aws) · [cipi.yml](https://cipi.sh/docs/yml)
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
8. [Database, cache and queues on AWS](#database-cache-and-queues-on-aws)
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
            RDS for MariaDB (cipi-<server>-db) · ElastiCache for Valkey (cipi-<server>-cache)  ◄── TLS, two private /27,
            SQS default- and webhooks-cipi-billing (+ -dlq) · SES (example.com)                    no public address;
            S3 cipi-billing-… (PDFs, exports) · SSM Parameter Store /cipi/billing/*                 the server and Lambda
                                                                                                   reach them alike
            EC2 · the Cipi server: nginx · PHP-FPM · workers (queue:work sqs) · scheduler
```

- **nginx stays the front door.** Each Lambda prefix gets a `location` that hands the request to a small proxy on the server. The proxy turns it into the event Bref reads and invokes the function through the Lambda API, with a key that may only invoke this server's functions. Every header reaches the app (`Authorization` and the app's basic auth included), and the app sees the real host and address.
- **Lambda gives each request an instance of its own.** A month-end batch of PDFs or a storm of webhooks scales out on Lambda, up to the concurrency you allow, and never fills the server's PHP-FPM pool. Past the cap, the proxy answers `503` with `Retry-After: 1`.
- **The state lives on AWS.** `cipi.yml` moves the database to RDS, the cache, the rate limits and the sessions to ElastiCache for Valkey, and the jobs to SQS. The server's PHP-FPM and the functions reach the same instances, over TLS, in the server's VPC. The workers and the scheduler stay on EC2.

## What the demo app shows

| On the page | Served by | What it proves |
| --- | --- | --- |
| The dashboard, `/runtime` and the `X-Cipi-Runtime` header | The server | Everything outside the three prefixes stays on nginx and PHP-FPM |
| **Where the state lives** card, `/runtime` → `state` | Read from the app's configuration | Which service holds each piece — the server, or RDS, ElastiCache, SQS, S3, SES — before and after `sudo cipi yml apply` (services only, never endpoints) |
| `/pdf/runtime` | Lambda | The same code, under a Lambda prefix: function, version (alias `live`), instance, **cold start** |
| **PDF** and **30-page PDF** links | Lambda (`/pdf/`) | Signed URLs made on the server, checked on Lambda with the same `APP_KEY` (Cipi moved it to SSM). Dompdf renders on the function's CPU, writes to S3 and redirects to a signed S3 URL (Lambda answers carry ~6 MB at most). *Last PDFs* shows where, how long, how much memory |
| `/exports/invoices.csv` | Lambda (`/exports/`) | An export written to the app's bucket, read through a signed link |
| `/exports/heavy?seconds=40` | Lambda (`/exports/`) | **40 seconds** of CPU: impossible behind API Gateway (28 s), fine in offload mode (timeout 120 s here, 900 s at most) |
| `demo:webhook-storm` | Lambda (`/webhooks/`) | A burst of signed webhooks: HMAC checked on Lambda (the raw body and every header arrive intact), idempotent per event id (a unique key on RDS), how many instances answered, the `503`s of the concurrency cap |
| *Processed by the worker*, invoices turning **paid** | Queued on SQS (`webhooks-cipi-billing`), run by the server's workers | A burst waits on SQS, whatever happens to the server, and is worked off at the workers' pace |
| **Email** form | Queued on SQS (`default-cipi-billing`), run by the server's worker, through SES | The worker attaches the PDF Lambda left in S3 and sends it with the app's own SES identity |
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
| **The state off the server, from the same file** | Three more keys of `cipi.yml` move the database to RDS (daily snapshots kept 7 days, point-in-time recovery, encryption, storage that grows by itself), the cache, rate limits and sessions to ElastiCache for Valkey, and the jobs to SQS, each queue with a dead-letter queue. The Lambda routes reach RDS and ElastiCache directly, not through the server's sockets. |
| **Webhooks that can't get lost** | A notification accepted on Lambda is a message on SQS: it waits there if the workers are busy, restarting or down, and one whose worker keeps dying ends in the dead-letter queue, not in the void. |
| **Every interface, no lock-in** | Shell, panel, REST API, PHP SDK, `cipi-cli`, MCP; every change in the audit ledger. `sudo cipi serverless eject billing` writes a plain Bref `serverless.yml`. |

### Cons and limits

| | |
| --- | --- |
| **The server is still on the path** | Every request enters through its nginx, its bandwidth and its uptime. If the server is down, the Lambda routes are down too. |
| **One more hop** | nginx → local proxy → Lambda Invoke API → function: a few tens of milliseconds more than PHP-FPM, plus a cold start when a new instance starts. Fine for a PDF, wasteful for a tiny JSON route. |
| **Payload limits** | About 4 MB per request (`413` above) and about 6 MB per answer. Large files go through S3 with signed URLs, as this demo does. No streamed answers. |
| **The concurrency quota** | New AWS accounts often have 10 concurrent executions in all: you meet `503` sooner than you expect. Ask AWS for more (Service Quotas → Lambda). |
| **Code changes on those routes** | No writes to the local disk (only `/tmp`, per instance), sessions and cache in a shared store, no dev dependencies at runtime, no Chromium in the function (Browsershot: use Dompdf/mPDF, a Lambda layer that brings Chromium, or keep that route on the server). |
| **Database connections** | Each Lambda instance opens its own to RDS: `concurrency` caps them, and a `db.t4g.micro` accepts few. There is no RDS Proxy: size the class (`aws.database.class`) or keep `concurrency` low. A webhook storm opens up to `concurrency` connections at once. |
| **Fixed costs** | RDS and ElastiCache are billed by the hour, used or not, plus storage and backups. A deleted RDS instance leaves a final snapshot and its automated backups, yours to delete. One instance of each, without a standby: no failover. |
| **A maintenance window, once** | The database is copied with the app in maintenance (`php artisan down`): seconds for a small database, minutes for gigabytes. |
| **Habits to drop** | `php artisan cache:clear` is refused on the shared ElastiCache instance (other apps' keys live there): forget keys by name. SQS delays jobs 15 minutes at most, and Horizon needs Redis: no Horizon with `aws.queues`. |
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
| If the server is down | Everything fails: nginx is the front door | With the state on AWS and `--nat=gateway`, pages keep working |
| Going back | `sudo cipi serverless disable` | `failback` + DNS |
| Extra AWS services | None | API Gateway, CloudFront, ACM |

## Before you start

- An **AWS account** where you can create EC2 instances and IAM policies. A throwaway account or an AWS Organizations sandbox is ideal: [Turn it all off](#turn-it-all-off) removes everything.
- A **region** where Bref publishes its PHP layers (all the main ones do). The functions, SES and the bucket live in the server's region.
- A **domain** whose DNS you can edit: an `A` record for the app and three `CNAME` records for SES's DKIM.
- **A budget for a few hours of RDS and ElastiCache.** They are billed by the hour from the moment they exist, used or not; the demo uses the smallest classes (`db.t4g.micro`, `cache.t4g.micro`). Everything else is pay-per-use.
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

It prints four JSON documents, with your account and region filled in. In the **IAM console**:

1. **Policies → Create policy → JSON**: the first document, named **`cipi-app-boundary`**. The most any app of this server can ever do; its `AppQueues` statement lets an app use queues named `*-cipi-*`, and nothing else on SQS.
2. **Policies → Create policy → JSON**: the second, named **`cipi-server`**. What Cipi itself may do.
3. **Policies → Create policy → JSON**: the third, named **`cipi-server-lambda`**. Its statements whose `Sid` starts with `Primary` are for primary mode only (CloudFront, API Gateway, ACM): offload mode doesn't need them, you may leave them out.
4. **Policies → Create policy → JSON**: the fourth, named **`cipi-server-data`**. RDS and ElastiCache instances, their subnets and security group, the apps' cache users and queues, all named `cipi-…`.
5. **Roles → Create role → AWS service: EC2**: attach `cipi-server`, `cipi-server-lambda` and `cipi-server-data`, name the role **`cipi-server`**.
6. **EC2 → the instance → Actions → Security → Modify IAM role**: choose `cipi-server`.

Without one of them, Cipi stops before creating anything and says which statement is missing.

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

Open `https://billing.example.com`: the dashboard lists the invoices. The PDF links already work, rendered **on the server**: the routes are the same code, and nginx serves them until Lambda takes them. The **Where the state lives** card says *server* everywhere, for now.

### 6. Make the environment Lambda-ready

The code of this repository is ready already ([what changed and where](#repository-layout)). A few settings of the `.env` are yours to write (`env.required` in `cipi.yml` blocks the plan until they exist):

```bash
sudo cipi app env billing --set=WEBHOOK_SECRET=$(openssl rand -hex 32)
sudo cipi app env billing --set=APP_MAINTENANCE_DRIVER=cache    # artisan down reaches the server and Lambda alike
sudo cipi app env billing --set=APP_MAINTENANCE_STORE=redis     # ElastiCache, once the cache moves
sudo cipi app env billing --set=MAIL_FROM_ADDRESS=billing@example.com
```

Leave `DB_*`, `REDIS_*`, `SESSION_DRIVER`, `CACHE_STORE` and `QUEUE_CONNECTION` alone: the apply of the next step writes them for RDS, ElastiCache and SQS, and the mail and file settings for SES and S3. Ask the doctor what the code needs for them:

```bash
sudo cipi aws doctor billing
```

It checks for a Redis client for PHP (the `redis` extension, installed with every PHP by Cipi) and `aws/aws-sdk-php`, which this repository requires for SES and SQS alike.

### 7. Turn on SES, S3 and Lambda with cipi.yml

Edit [`cipi.yml`](cipi.yml): put your domain in `health.url` and `aws.mail.domain`. Commit, push, let the webhook deploy (or `sudo cipi deploy billing`). Then:

```bash
sudo cipi yml plan billing
```

It lists every change and every blocker: the worker, the scheduler and the health check, then

```text
AWS SES: send mail as example.com
AWS S3: attach a bucket
AWS RDS: copy the database of 'billing' to the server's shared instance — fixed monthly cost; maintenance during the copy
AWS ElastiCache: cache and sessions of 'billing' on the server's shared instance — everyone signs in again once
AWS SQS: the jobs of 'billing' on default,webhooks (each with a dead-letter queue)
Lambda: offload (on), routes /pdf/, /exports/, /webhooks/, 2048 MB, 120 s, concurrency 10
```

A blocker names what is missing: AWS not set up on the server, the `cipi-server-data` policy, a domain that is not the app's, an `env.required` key such as `WEBHOOK_SECRET` not in the `.env`. Nothing has changed yet. Pick a quiet moment — the database copy puts the app in maintenance for a few seconds or minutes — then apply it, and let every deploy apply it from now on:

```bash
sudo cipi yml apply billing
sudo cipi yml auto billing on
```

The first apply takes a while — each instance takes 5 to 15 minutes to create, and the command waits — and runs, in this order:

1. **SES**: creates the identity of `example.com` with Easy DKIM, the app's IAM user `cipi-billing`, and writes `MAIL_MAILER=ses` and the app's key in the `.env`.
2. **S3**: creates the bucket `cipi-billing-…` (versioning, ACLs off, HTTPS only, all private) and writes `FILESYSTEM_DISK=s3` and `AWS_BUCKET`.
3. **RDS**: the first time, the network for the server's data (two private `/27` subnets in two zones, a route table with no way out, a security group that lets in the server and the functions' subnet) and the shared instance `cipi-<server>-db`: MariaDB at the server's major version, encrypted, private, deletion protection on, 7 days of backups. The app keeps running on the server's database meanwhile. Then the database `billing` and its user, **maintenance mode**, dump on the server, restore on RDS, and the `.env` gets the endpoint, the user, the password and `MYSQL_ATTR_SSL_CA` (TLS). The config is cached again, the workers restarted, the app back up. The server's database stays as it was, unused.
4. **ElastiCache**: the shared instance `cipi-<server>-cache` (Valkey, one node, TLS, encrypted at rest), a user that reaches only `cipi_billing:*`, and `REDIS_URL=tls://…`, `REDIS_PREFIX`, `CACHE_STORE=redis`, `SESSION_DRIVER=redis`. The cache is not copied (it fills itself again).
5. **SQS**: `default-cipi-billing` and `webhooks-cipi-billing`, each with a dead-letter queue (after 5 receives, kept 14 days); `QUEUE_CONNECTION=sqs` with `SQS_PREFIX`, `SQS_QUEUE=default` and `SQS_SUFFIX`, so `onQueue('webhooks')` reads `webhooks-cipi-billing`. Both workers switch to `queue:work sqs`.
6. **Lambda**: creates the role `cipi-billing-lambda` (with the app's SES, S3 and queues) and the function `cipi-billing-web`, packages the live release (with the RDS certificate authorities), moves the `.env` to SSM, checks the function on `/up`, publishes a version on `live`, and **only then** adds the three `location` blocks to nginx, checks it with `nginx -t` and reloads it. If anything fails before that, the routes stay on the server.

Deploy once more, so that the server's cached config reads every new value (and the function gets it too), then check where everything is:

```bash
sudo cipi deploy billing
sudo cipi aws status billing             # mail, files, database, cache, queues — and the jobs waiting
sudo cipi aws doctor billing             # RDS and ElastiCache answer from the server
sudo cipi serverless doctor billing      # Bref, the layer, sessions and cache off files, vendor/ size…
```

The dashboard's **Where the state lives** card now says RDS, ElastiCache, SQS, S3 and SES.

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
curl -s  https://billing.example.com/pdf/runtime | jq                       # "where": "lambda", "cold_start": true, .state: RDS, ElastiCache, SQS…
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

(Your numbers will differ.) The 202s are messages on `webhooks-cipi-billing`: the invoices turn **paid** as the server's two workers drain it. What each side saw:

```bash
sudo cipi aws status billing                                     # the jobs still waiting on each queue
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

Migrations don't need Lambda: they run on the server at each deploy, against the same database on RDS.

### The database, the cache, the queues

```bash
sudo cipi aws status billing             # where each piece is, the jobs waiting on each queue
sudo cipi aws doctor billing             # RDS and ElastiCache answer, the packages are there
sudo cipi aws instances                  # the server's RDS and ElastiCache instances, the apps on each
sudo cipi db backup billing              # dumped from RDS; `cipi db restore` puts it back there
sudo cipi aws database billing           # the instance, the endpoint, since when
```

RDS also keeps its own automated backups for 7 days, with point-in-time recovery. Add a queue by adding its name to `aws.queues` and a worker for it to `workers.queues`. A bigger instance: `aws.database.class: db.t4g.small` (for an instance created from now on), or `dedicated: true` for one of the app's own — switching between shared and dedicated blocks the plan until the app's database there is destroyed. The panel shows the same under **App → AWS** and **Server → AWS**.

### Tune it

```yaml
serverless:
  mode: offload
  web:
    memory: 3008         # more CPU for Dompdf (1769 MB = 1 vCPU), up to 10240
    timeout: 300         # up to 900; nginx waits 15 s more
    concurrency: 25      # raise it with the account's Lambda quota, and with RDS's max_connections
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
| `aws.database: true` | The database copied to the server's shared RDS instance, `DB_*` over TLS | `sudo cipi aws database billing on` |
| `aws.cache.sessions: true` | Cache, rate limits and sessions on the server's shared ElastiCache instance, `REDIS_URL=tls://…` | `sudo cipi aws cache billing on --sessions` |
| `aws.queues: [default, webhooks]` | Two queues of the app's own with their dead-letter queues, `QUEUE_CONNECTION=sqs`, the workers on `queue:work sqs` | `sudo cipi aws queues billing on --names=default,webhooks` |
| `serverless.mode: offload` + `offload.routes` | Role, functions, SSM parameters, the nginx `location` blocks | `sudo cipi serverless enable billing --mode=offload --routes=/pdf/,/exports/,/webhooks/` |
| `serverless.web.*` | Memory, timeout, concurrency | `--memory`, `--timeout`, `--concurrency` |
| `workers.queues`, `schedule`, `health` | The worker, the cron, the health check of each deploy (and of each release on Lambda) | `sudo cipi worker`, `sudo cipi health set` |
| `env.required` | Nothing: the plan blocks while a key is missing from the `.env` | — |

- **Without an `aws:` or `serverless:` key, the file changes nothing.** With one, the file decides: what it leaves out under `aws:` is turned off (detached, never deleted), and `serverless: false` turns Lambda off.
- **A database is moved only by you**, with `sudo cipi yml apply billing`: the apply after a deploy blocks on it, and on any instance not there yet. A database left out of the file while the app uses RDS blocks the plan too, instead of going back silently: `sudo cipi aws database billing off --yes` is yours to run.
- Check the file before you push, with the very parser the server runs: [`scripts/validate-cipi-yml.sh`](scripts/validate-cipi-yml.sh) (CI runs it on every pull request). `sudo cipi yml plan billing` adds what only the server knows: AWS set up, the app's domains, prefixes already used by a proxy or a redirect.

## Database, cache and queues on AWS

`aws.database`, `aws.cache` and `aws.queues` move the app's state off the server, where the server's PHP-FPM and the Lambda routes reach it alike. What changes, and what to know:

- **The database** is the server's engine and major version on RDS (MariaDB here), in the server's VPC, never public. Every connection uses TLS: Laravel's `config/database.php` already reads `MYSQL_ATTR_SSL_CA`, which Cipi points at the RDS certificate authorities, on the server and in the Lambda package alike. Migrations still run on the server at each deploy. **Connections are the limit to watch**: each Lambda instance opens one, and there is no RDS Proxy, so keep `concurrency` under what the class allows, with room for PHP-FPM and the workers.
- **The cache, the rate limits and the sessions** are on ElastiCache for Valkey, one node, cluster mode off. On the shared instance the app's user reaches only its keys (`cipi_billing:…`, through `REDIS_PREFIX`) and cannot run `FLUSHALL`, `FLUSHDB`, `KEYS` or `CONFIG`: **`php artisan cache:clear` is refused**. Forget keys by name, or use `dedicated: true`.
- **The jobs** wait on SQS: `default-cipi-billing` and `webhooks-cipi-billing`, with a 15-minute visibility timeout and a dead-letter queue after 5 receives. Laravel still records failed jobs in `failed_jobs`. A job dispatched on Lambda reaches SQS with the function's role, which Cipi grants the app's queues and no others. **SQS delays jobs 15 minutes at most**, and **Horizon** (Redis only) cannot run with `aws.queues`.
- **Lambda still doesn't run the queue**: `serverless.queues` is refused as not available yet. The server's workers run the jobs.
- **Backups**: `sudo cipi db backup billing` and the backup profiles dump the database from RDS, and a restore puts it back there.

### Going back

```bash
sudo cipi aws queues billing off              # jobs back on the database connection (let the queues empty first)
sudo cipi aws cache billing off               # back to Valkey on the server
sudo cipi aws database billing off --yes      # back to the server's database, as it was when it moved
```

Turning off never deletes. What the app wrote on RDS since the move stays there: to keep it, `sudo cipi db backup billing` before `off`, then `sudo cipi db restore billing <the backup>` after.

## Turn it all off

Follow the order: each step undoes what the one before it relies on. What is billed while it exists is marked 💲.

### 1. Lambda off for the app 💲

```bash
sudo cipi serverless disable billing
```

Sends the routes back to nginx first, then deletes the functions `cipi-billing-web` and `cipi-billing-artisan`, their log groups, the role `cipi-billing-lambda` and the parameters `/cipi/billing/*`. The app keeps running on the server, as before, PDFs included.

The `cipi.yml` way: `serverless: false`, commit, deploy (with auto-apply on).

### 2. Database, cache and queues: back on the server, then deleted 💲

```bash
sudo cipi aws queues billing off                     # the workers back on the database connection
sudo cipi aws cache billing off                      # back to Valkey on the server
sudo cipi aws database billing off --yes             # back to the server's database (what was written on RDS stays there)
```

Then delete them, from the server's shell only:

```bash
sudo cipi aws queues billing destroy --confirm=billing     # the queues and their dead-letter queues
sudo cipi aws cache billing destroy --confirm=billing      # the app's cache user
sudo cipi aws database billing destroy --confirm=billing   # a last dump to /var/backups/cipi-aws, then the database and its user
sudo cipi aws instances                                    # the server's instances, now used by no app
sudo cipi aws instances destroy cipi-<server>-db --confirm=cipi-<server>-db
sudo cipi aws instances destroy cipi-<server>-cache --confirm=cipi-<server>-cache
```

`instances destroy` turns RDS's deletion protection off and deletes the instance **with a final snapshot**, and RDS keeps the instance's automated backups for their retention: both are billed storage. Delete them in **RDS → Snapshots** and **RDS → Automated backups → Retained** once you are sure.

### 3. SES and S3 detached, then deleted 💲

```bash
sudo cipi aws mail billing off                   # the app's earlier mail settings come back
sudo cipi aws storage billing off                # back to the server's disk
```

The `cipi.yml` way, once the database is back on the server (`off --yes` above): an empty `aws:` key turns off every service it leaves out — mail, files, cache, queues:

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

### 4. Lambda off the server 💲

```bash
sudo cipi serverless uninstall
```

Removes what `setup` made: the proxy, the forwarding sockets, the firewall rules, the bucket `cipi-lambda-…`, the invoke-only user, the NAT (instance route or gateway), the security groups and the subnet. Lambda keeps the network interfaces of deleted functions for up to about 20 minutes: if a step stops there, `uninstall` says so. Run it again later.

### 5. AWS off the server

```bash
sudo cipi aws uninstall                          # the metadata guard, the network of RDS and ElastiCache, the server's AWS settings
```

Refused while an app still has anything on AWS, or an instance is left: it says what.

### 6. The AWS console 💲

1. **EC2 → the instance → Actions → Security → Modify IAM role**: none. Then **IAM → Roles**: delete `cipi-server`. **IAM → Policies**: delete `cipi-server-data`, `cipi-server-lambda`, `cipi-server`, `cipi-app-boundary`.
2. **EC2 → Instances**: terminate the instance (its root EBS volume goes with it, unless you changed *Delete on termination*).
3. **EC2 → Elastic IPs**: release the address. **An Elastic IP left unattached is billed by the hour.**
4. **EC2 → Snapshots / Volumes**: delete any you made.
5. **RDS → Snapshots** and **RDS → Automated backups → Retained**: delete the final snapshot and the backups of `cipi-<server>-db`.
6. **SES**: delete the email address identities you verified by hand for the sandbox.
7. **Your DNS**: delete the DKIM `CNAME` records and the app's records.

### 7. Check that nothing is left

```bash
./scripts/aws-leftovers.sh eu-south-1
```

Read-only. It lists, in the server's region (and in `us-east-1`, for primary mode's CloudFront and certificates), what Cipi's `aws` and `serverless` commands create: instances with the `cipi-server` role, unattached Elastic IPs and volumes, NAT gateways, subnets, security groups, Lambda's network interfaces, functions, log groups, SSM parameters, RDS instances, their snapshots and retained backups, ElastiCache instances, users and snapshots, SQS queues, `cipi-*` buckets, SES identities, IAM users, roles and policies. It exits with 0 when nothing is left. Check **Billing → Bills** the next day too.

## Costs

AWS bills your account directly; Cipi charges nothing.

| Kind | What | While the demo is idle |
| --- | --- | --- |
| Fixed | The EC2 instance, its EBS disk, the Elastic IP (also when unattached) | Billed |
| Fixed | The RDS instance (`db.t4g.micro`) with its storage and backups, the ElastiCache node (`cache.t4g.micro`): by the hour, used or not. One of each serves every app of the server | Billed |
| Fixed, after the teardown | RDS's final snapshot and retained automated backups, until you delete them | Billed |
| Fixed, if chosen | A NAT gateway (`--nat=gateway`): hourly and per GB | Billed |
| Per use | Lambda (requests, GB-seconds), S3, SES, SQS (the workers' polling too, a little), CloudWatch Logs (kept 14 days), traffic between the two zones of RDS and ElastiCache | A few cents, often inside the free tier |
| Free | SSM standard parameters | — |

No API Gateway, CloudFront or certificate: offload mode doesn't create them. See [RDS pricing](https://aws.amazon.com/rds/pricing/) and [ElastiCache pricing](https://aws.amazon.com/elasticache/pricing/) for your region.

## Troubleshooting

| What you see | What to do |
| --- | --- |
| `yml plan` blocks: AWS is not set up | `sudo cipi aws install`, after attaching the role (step 3) |
| `yml plan` blocks on `WEBHOOK_SECRET` | `env.required`: set it (step 6) |
| `AccessDenied` while creating the RDS or ElastiCache instance | The `cipi-server-data` policy is not attached to the role (step 3) |
| `the boundary does not allow … AppQueues` | Update `cipi-app-boundary` with the first document `sudo cipi aws policy` prints now |
| The auto-apply after a deploy blocks on `aws.database` or `aws.cache` | On purpose: moving a database and creating an instance wait for `sudo cipi yml apply billing`, run by you |
| The copy is refused: RDS already holds tables | The app was on RDS before: `sudo cipi aws database billing on --replace` copies over them, `--no-copy` uses them |
| `SQLSTATE[HY000] [2002]` or a timeout after the move | `sudo cipi aws doctor billing`; on Lambda, `sudo cipi serverless env sync billing`. A security group changed by hand? |
| `NOPERM`, or `cache:clear` fails | The shared ElastiCache instance refuses commands that touch other apps' keys: forget keys by name, or `dedicated: true` |
| Webhooks answered `202` but invoices stay open | The jobs wait on `webhooks-cipi-billing`: `sudo cipi aws status billing`, then `sudo cipi worker restart billing` |
| `enable` says Bref is missing, or has no layer for the app's PHP | The release must have `bref/bref` 3 in `composer.lock`: deploy this repository again. `app.php` must be 8.2–8.5 |
| A Lambda route answers `502` | `sudo cipi serverless logs billing --since=15m`: the function failed. Often a class from a dev dependency, or a write outside `/tmp`. `sudo journalctl -u cipi-lambda-proxy` says what the proxy saw |
| A Lambda route answers `503` | The function is at its concurrency: raise `concurrency`, or the account's quota |
| A Lambda route answers `413` | The body is over about 4 MB: upload to S3 with a signed URL instead |
| A PDF link answers `403` | The link expired (1 hour), or the function has another `APP_KEY`: `sudo cipi serverless env sync billing` |
| `/webhooks/payments` answers `401` | The sender and the app don't share `WEBHOOK_SECRET`, or the function didn't read the new one yet: `sudo cipi serverless env sync billing` |
| "The PDF could not be written to the 'local' disk" | On Lambda the disk must be S3: `aws.storage` in `cipi.yml`, then `sudo cipi deploy billing` |
| The Email job stays `queued` | The worker: `sudo cipi aws status billing` shows the jobs waiting on SQS; `sudo cipi worker restart billing`. `failed` with *Email address is not verified*: the SES sandbox |
| A job is processed twice | It ran longer than SQS's 15-minute visibility timeout: split it |
| The function cannot reach the database or the cache | `sudo cipi aws doctor billing`, then `sudo cipi serverless env sync billing` after any change to `DB_*` or `REDIS_*` |
| A call to S3, SES or SQS times out on Lambda | With `--nat=instance` the server must be up: `sudo cipi serverless setup` puts the route back |
| `uninstall` stops at the subnet or a security group | Lambda still holds network interfaces of deleted functions: run it again in about 20 minutes |

More in the [docs' troubleshooting](https://cipi.sh/docs/serverless#troubleshooting) and the [guide's](https://cipi.sh/guides/laravel-lambda-offload-routes#troubleshooting).

## Run it locally

```bash
composer run setup              # composer install, .env, key, SQLite, migrations, npm build
php artisan demo:seed
php artisan serve
php artisan queue:work --queue=webhooks,default    # the webhook and mail jobs (MAIL_MAILER=log writes mail to storage/logs)
```

Locally every route runs in the same PHP: it is the code path the server runs before `enable`. To try the webhooks, set `WEBHOOK_SECRET` in `.env`, then `php artisan demo:webhook-storm --url=http://127.0.0.1:8000/webhooks/payments --count=20 --concurrency=1` (`artisan serve` answers one request at a time). The tests: `php artisan test`.

## Repository layout

What makes these routes Lambda-ready, file by file ([the checklist](https://cipi.sh/guides/laravel-app-ready-for-lambda#checklist)):

| File | What it does for Lambda |
| --- | --- |
| [`composer.json`](composer.json) | `bref/bref` 3, `bref/laravel-bridge`, `bref/secrets-loader`; `aws/aws-sdk-php` (SES and SQS), `league/flysystem-aws-s3-v3` (S3), `barryvdh/laravel-dompdf` (PDFs in PHP: no Chromium needed). Nothing else for RDS and ElastiCache: TLS comes from `MYSQL_ATTR_SSL_CA` and `REDIS_URL` |
| [`cipi.yml`](cipi.yml) | Workers for two queues, scheduler, health check, SES, S3, RDS, ElastiCache (with sessions), SQS, Lambda in offload mode for `/pdf/`, `/exports/`, `/webhooks/` |
| [`routes/web.php`](routes/web.php) | Which routes sit under the Lambda prefixes, and which stay on the server |
| [`app/Support/InvoicePdf.php`](app/Support/InvoicePdf.php), [`app/Http/Controllers/PdfController.php`](app/Http/Controllers/PdfController.php) | Render on the function, write to S3, redirect to a signed S3 URL (answers over ~6 MB can't come back from Lambda) |
| [`app/Http/Controllers/ExportController.php`](app/Http/Controllers/ExportController.php) | A CSV export to S3, and a 40-second report beyond API Gateway's 28 s |
| [`app/Http/Controllers/WebhookController.php`](app/Http/Controllers/WebhookController.php), [`app/Jobs/ProcessPaymentEvent.php`](app/Jobs/ProcessPaymentEvent.php) | HMAC on the raw body, idempotent per event, the work queued on `webhooks` (SQS) for the server's workers |
| [`app/Console/Commands/WebhookStorm.php`](app/Console/Commands/WebhookStorm.php) | A burst of signed webhooks, with the instances, cold starts and `503`s it met |
| [`app/Jobs/EmailInvoice.php`](app/Jobs/EmailInvoice.php), [`app/Mail/InvoiceMail.php`](app/Mail/InvoiceMail.php) | The worker attaches the PDF from S3 and sends it through SES |
| [`app/Support/Runtime.php`](app/Support/Runtime.php), [`app/Http/Middleware/AddRuntimeHeader.php`](app/Http/Middleware/AddRuntimeHeader.php) | Where a request runs: Lambda's variables, `/tmp` per instance, the `X-Cipi-Runtime` header |
| [`app/Support/Backends.php`](app/Support/Backends.php) | Where the state lives, read from the configuration Cipi writes: RDS, ElastiCache, SQS, S3, SES or the server |
| [`app/Console/Commands/SeedDemo.php`](app/Console/Commands/SeedDemo.php) | Demo data without Faker, which deploys don't install |
| [`scripts/validate-cipi-yml.sh`](scripts/validate-cipi-yml.sh) | `cipi.yml` checked with Cipi's own parser |
| [`scripts/aws-leftovers.sh`](scripts/aws-leftovers.sh) | What is still on the AWS account after the teardown (read-only) |

## License

MIT. Cipi is open source: [github.com/cipi-sh/cipi](https://github.com/cipi-sh/cipi) · [cipi.sh](https://cipi.sh)
