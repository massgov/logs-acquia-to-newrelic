<?php

namespace Massgov\LogsAcquiaToNewrelic;

/** Tracks the subscriptions and received logs for one WebSocket connection. */
final class LogStreamSubscriptions
{
    private const STABLE_CONNECTION_SECONDS = 30;

    /** @var array<string, array<string, bool>> Requested servers, with true for confirmed subscriptions. */
    private array $sources = [];
    private array $receivedLogTypes = [];
    private ?int $confirmedAt = null;

    public function __construct(private readonly bool $varnishPreviouslyConfirmed = false)
    {
    }

    public function hasRequestsFor(string $type): bool
    {
        return isset($this->sources[$type]);
    }

    public function hasRequest(string $type, string $server): bool
    {
        return isset($this->sources[$type][$server]);
    }

    public function request(string $type, string $server): void
    {
        $this->sources[$type][$server] ??= false;
    }

    public function confirm(string $type, string $server, bool $receivedLog): void
    {
        $this->sources[$type][$server] = true;
        $this->confirmedAt ??= hrtime(true);
        if ($receivedLog) {
            $this->receivedLogTypes[$type] = true;
        }
    }

    public function reject(string $type, string $server): void
    {
        // Keep the type's entry so an exhausted set is distinguishable from a type Acquia never offered.
        unset($this->sources[$type][$server]);
    }

    /** @return list<string> Expected types that need a reconnect once setup is complete. */
    public function unavailableLogTypes(bool $waitingForVarnishOffer = false): array
    {
        $unavailable = [];
        if (($this->sources['drupal-watchdog'] ?? null) === []) {
            $unavailable[] = 'drupal-watchdog';
        }
        if (($this->hasRequestsFor('varnish-request') || ($this->varnishPreviouslyConfirmed && !$waitingForVarnishOffer))
            && !in_array(true, $this->sources['varnish-request'] ?? [], true)) {
            $unavailable[] = 'varnish-request';
        }
        return $unavailable;
    }

    public function hasConfirmedSubscription(): bool
    {
        foreach ($this->sources as $servers) {
            if (in_array(true, $servers, true)) {
                return true;
            }
        }
        return false;
    }

    public function hasWatchdogSource(): bool
    {
        return !empty($this->sources['drupal-watchdog']);
    }

    public function isHealthy(bool $watchdogInactivityReported): bool
    {
        $unavailable = $this->unavailableLogTypes();
        if ($watchdogInactivityReported) {
            $unavailable[] = 'drupal-watchdog';
        }
        if (array_diff($unavailable, array_keys($this->receivedLogTypes))) {
            return false;
        }
        return $this->confirmedAt !== null && ($this->receivedLogTypes !== []
            || hrtime(true) - $this->confirmedAt >= self::STABLE_CONNECTION_SECONDS * 1_000_000_000);
    }
}
