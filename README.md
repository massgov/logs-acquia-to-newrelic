# Logs Acquia to New Relic

## Table of Contents
- [Overview](#overview)
- [Tests](#tests)
- [Project Contacts](#project-contacts)
- [Knowledge History](#knowledge-history)


## Overview
Fetch logs from Acquia Log stream, massage, and POST to New Relic Logs.


## Tests

From the repository root, run the subscription regression test with the supported PHP 8.3 CLI.

```sh
php tests/LogStreamSubscriptionsTest.php
```


## Project Contacts

| Name     | Role  | Email                                                               |
|----------|-------|---------------------------------------------------------------------|
| SSR-Team | Infra | [EOTSS-DL-DigitalSSR@mass.gov](mailto:EOTSS-DL-DigitalSSR@mass.gov) |
|          |       |                                                                     |


## Knowledge History
This section is to be used to describe history of knowledge around the project in a `change log` fashion

Can be used described here, or moved to a new file. If moved, add reference to `docs.manifest` so that can be uploaded to doc site for better.


#### Usage

```sh
./index.php mass:logstream --logtypes=varnish-request --logtypes=drupal-watchdog
```

Redirect standard output to suppress console logs.

#### Log types

Repeat `--logtypes` to select multiple types on the command line, or set `LOG_TYPES` to a comma-separated list. Explicit `--logtypes` options take precedence. With neither set, the collector requests all eight types below as Acquia offers them. The list comes from the `typhonius/acquia-logstream` dependency.

| Value | Log stream |
| --- | --- |
| `bal-request` | Load balancer requests |
| `varnish-request` | Varnish requests |
| `apache-request` | Apache requests |
| `apache-error` | Apache errors |
| `php-error` | PHP errors |
| `drupal-watchdog` | Drupal Watchdog events |
| `drupal-request` | Drupal requests |
| `mysql-slow` | MySQL slow queries |

#### Required Environment variables
- AC_API2_KEY
- AC_API2_SECRET
- AC_API_ENVIRONMENT_UUID (see Prod entry in self.site.yml)
- NR_LICENSE_KEY

#### Connection timeouts and retries

1. **Fetch connection details.** Each Acquia OAuth or logstream API request has 15 seconds. Each connection attempt fetches a fresh WebSocket URL and authentication parameters. A logstream API HTTP 401 triggers one retry with a fresh OAuth token. Confirmed credential rejections end the collector immediately.
2. **Open the WebSocket.** The WebSocket handshake has 10 seconds to complete the HTTP upgrade.
3. **Confirm subscriptions.** A 10-second setup window starts after the upgrade. If Acquia first offers Watchdog or Varnish outside setup, the collector reopens the window for 10 seconds. An Acquia acknowledgment or a matching log line confirms a subscription. On a mixed reconnect, previously confirmed Varnish has up to 20 seconds after the upgrade to be offered. A Varnish offer that arrives in the extra window gets 10 seconds to confirm. The collector retries if the expected offer or confirmation misses its deadline. Requested Watchdog needs a pending or confirmed source, so a quiet Watchdog can stay connected without an acknowledgment.
4. **Watch for Watchdog activity.** The one-hour inactivity clock starts with the first Watchdog subscription request, continues across reconnects, and resets only on a matching Watchdog line. After that deadline, an upgraded WebSocket has two minutes to receive a matching Watchdog line, including when the deadline expires during its setup. If the recovery window expires, the collector closes the socket and counts the attempt as a failure.
5. **Reconnect or exit.** The first retry waits a random 1–2 seconds. The delay range doubles on consecutive failures up to 15–30 seconds. The wait can be shortened as the Watchdog inactivity deadline approaches. A matching log or 30 seconds after subscription confirmation normally resets the failure count and retry delay. If an expected Varnish or requested Watchdog subscription remains unavailable, or Watchdog is still in recovery, the attempt counts as failed unless it received a matching line for the affected type. The collector exits after `MAX_CONSECUTIVE_FAILURES` consecutive failures, which defaults to 10.

#### Docker image
See [Docker Hub](https://hub.docker.com/repository/docker/massgov/logs-acquia-to-newrelic) for a containerized version of this command.

This Docker image is used in the [Digital Services Elk Stack](https://github.com/massgov/mds-elk) to stream logs to New Relic.

To manually build and push a new version of the container to Docker Hub:
1. From the latest main branch, run `docker build --platform linux/amd64 -t massgov/logs-acquia-to-newrelic:latest .`.
2. Run `docker push massgov/logs-acquia-to-newrelic:latest`.
