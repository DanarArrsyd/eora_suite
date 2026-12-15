# 48 — M7 light load test (A6)

Run 2026-12-15 on `main` 2f9f777 for M7-D4 (D-151): **15 people at the same time, list screens p95 < 2 s, postings p95 < 3 s, on a 4 GB profile.** Result: **passed**, with large margins, also at twice the people.

## Set-up

- **Never the operational server.** A separate copy of the office set-up on the development Mac: `compose.yaml` + `compose.server.yaml` (PHP-FPM with 8 workers behind nginx, Next.js standalone, PostgreSQL through PgBouncer, Redis, workers) + `infra/load/compose.load.yaml`, project `eora_load`, `APP_ENV=production`.
- **Memory:** Docker Desktop's machine has 3.8 GB, like the 4 GB WSL of the office PC.
- **CPU:** capped per container to roughly a 4-core PC (API 2, PostgreSQL 1.5, web 1, every other service 0.5). The Mac's cores (Apple M1) are probably faster than the office PC's, so the times below are a lower bound for the office.
- **Data:** the demo tenant `load-test` (`eora:demo:seed`, `:master`, `:stock`, `:m4`, `:m5`); receipts made during the runs add to it.
- **Load:** `infra/load/pilot.js` with k6 2.4.0 (image `grafana/k6:2.4.0`), from a container on the stack's network, so it goes through the web app as a browser does. Each virtual person signs in with its role's demo account, opens the lists that role uses, and reads 3–8 s between requests. Two roles also write or calculate:

  | Role | People | What they do |
  |---|---|---|
  | MAT | 4 | stock and receipts lists, a receipt (posting) every third round |
  | PPC | 3 | Control Tower overview, work orders, Daily Recovery and the MPS calculated |
  | QCI | 3 | dispositions and lots |
  | FGW, DLV | 3 | FG receipts, shipments, schedule lines |
  | OPR | 2 | production runs and postings |

  The bell (inbox) is read about once a minute. The roles chosen approve nothing, so no authenticator is involved.
- **How to repeat:** see `infra/load/run.sh`. Make the env file once with `scripts/ensure-server-env.sh`, then:

  ```bash
  EORA_LOAD_ENV=… sh infra/load/compose.sh up -d --build --wait
  EORA_LOAD_ENV=… sh infra/load/run.sh 10
  EORA_SCALE=2 EORA_LOAD_ENV=… sh infra/load/run.sh 6
  ```

## Results

| | 15 people, 10 min | 30 people, 6 min |
|---|---|---|
| List screens, median / p95 / max | 47 / 80 / 422 ms | 39 / 74 / 292 ms |
| Postings (receipts), median / p95 / max | 81 / 105 / 220 ms | 69 / 98 / 178 ms |
| Daily Recovery and MPS, median / p95 / max | 78 / 100 / 129 ms | 80 / 105 / 139 ms |
| Failed list and posting requests | 0 of 1,781 requests | 0 (22 sign-ins refused, see below) |
| Memory of the whole stack at its peak | 0.63 GB | 0.63 GB |
| Highest CPU | PostgreSQL 23 %, API 17 % | API 110 % of its 200 %, PostgreSQL 22 % |

- **Targets:** M7-D4 asks for 2 s and 3 s. Both are met by a factor of about 25.
- **Sign-ins:** in the run with 30 people, 8 people share one demo account. 22 sign-ins were refused by the limit of 5 a minute per account (D-B1-06) and succeeded on the retry, as designed. In the pilot every person has their own account.
- **Peaks:** the highest times come from the minute when everybody signs in: each password check is deliberately slow, and the API's CPU peaked then.
- **First to give way (W-11):** nothing gave way at 30 people. The API's CPU is the closest to its limit, during sign-ins.

## Not covered

These are the next candidates if the pilot shows slow screens:

- **Network:** the time through Cloudflare and the internet, about 30–100 ms per request.
- **CPU:** the office PC itself; its CPU may be slower than the capped Mac.
- **Data volume:** months of pilot data. The runs used a fresh demo tenant with a few hundred documents.
- **Heavier postings:** production postings, material issues and shipments. Receipts stand for postings here.
- **Imports and exports** running at the same time as the screens (doc 20 W-04 and W-05).
- **Longer runs:** a soak of several hours (W-10).
