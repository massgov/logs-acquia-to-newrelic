<?php

require __DIR__ . '/../src/LogStreamSubscriptions.php';

use Massgov\LogsAcquiaToNewrelic\LogStreamSubscriptions;

function expectSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message);
    }
}

$subscriptions = new LogStreamSubscriptions();
$subscriptions->request('drupal-watchdog', 'web-a');
expectSame(true, $subscriptions->hasWatchdogSource(), 'A pending Watchdog source is usable.');
expectSame([], $subscriptions->unavailableLogTypes(), 'An unoffered log type does not block setup.');

$subscriptions->request('varnish-request', 'web-a');
$subscriptions->confirm('drupal-watchdog', 'web-a', true);
expectSame(['varnish-request'], $subscriptions->unavailableLogTypes(), 'Watchdog traffic does not confirm Varnish.');
expectSame(false, $subscriptions->isHealthy(false), 'A stalled Varnish attempt counts toward the retry limit.');

$subscriptions->reject('varnish-request', 'web-a');
$subscriptions->request('varnish-request', 'web-b');
expectSame(['varnish-request'], $subscriptions->unavailableLogTypes(), 'A pending alternate Varnish source still needs confirmation.');
$subscriptions->confirm('varnish-request', 'web-b', false);
expectSame(true, $subscriptions->isHealthy(false), 'A confirmed alternate Varnish source restores health.');

$subscriptions = new LogStreamSubscriptions();
$subscriptions->request('varnish-request', 'web-a');
$subscriptions->confirm('varnish-request', 'web-a', true);
$subscriptions->request('drupal-watchdog', 'web-a');
$subscriptions->reject('drupal-watchdog', 'web-a');
expectSame(['drupal-watchdog'], $subscriptions->unavailableLogTypes(), 'A rejected Watchdog source remains unavailable despite Varnish traffic.');
expectSame(false, $subscriptions->hasRequest('drupal-watchdog', 'web-a'), 'A rejected source cannot confirm until another request is sent.');
$subscriptions->request('drupal-watchdog', 'web-b');
expectSame(true, $subscriptions->isHealthy(false), 'A quiet alternate Watchdog source can remain pending.');
expectSame(false, $subscriptions->isHealthy(true), 'Watchdog recovery requires a Watchdog line.');
$subscriptions->confirm('drupal-watchdog', 'web-b', true);
expectSame(true, $subscriptions->isHealthy(false), 'A matching Watchdog line restores health.');

$subscriptions = new LogStreamSubscriptions(varnishPreviouslyConfirmed: true);
$subscriptions->request('drupal-watchdog', 'web-a');
$subscriptions->confirm('drupal-watchdog', 'web-a', true);
expectSame(['varnish-request'], $subscriptions->unavailableLogTypes(), 'Previously confirmed Varnish is required after reconnecting.');
expectSame([], $subscriptions->unavailableLogTypes(waitingForVarnishOffer: true), 'An outstanding offer deadline defers the missing Varnish check.');
expectSame(false, $subscriptions->isHealthy(false), 'Watchdog traffic does not reset the failure count while Varnish is missing.');
$subscriptions->reject('drupal-watchdog', 'web-a');
expectSame(['drupal-watchdog'], $subscriptions->unavailableLogTypes(waitingForVarnishOffer: true), 'Waiting for a Varnish offer does not hide a Watchdog rejection.');
$subscriptions->request('drupal-watchdog', 'web-b');
$subscriptions->request('varnish-request', 'web-b');
expectSame(['varnish-request'], $subscriptions->unavailableLogTypes(), 'A new Varnish request still needs confirmation.');
expectSame(['varnish-request'], $subscriptions->unavailableLogTypes(waitingForVarnishOffer: true), 'Offer grace only covers Varnish sources that have not been offered.');
$subscriptions->confirm('varnish-request', 'web-b', false);
expectSame([], $subscriptions->unavailableLogTypes(), 'An alternate Varnish source can confirm after reconnecting.');
expectSame(true, $subscriptions->isHealthy(false), 'The confirmed Varnish subscription restores mixed-stream health.');

echo "Subscription state tests passed.\n";
