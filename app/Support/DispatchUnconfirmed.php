<?php

namespace App\Support;

use RuntimeException;

/**
 * A job was sent to the gateway, or may have been, but no answer came: the
 * connection dropped, reset or timed out after the request could have gone
 * out. The machine may have the job, so it isn't refused. A report from the
 * machine settles it; without one it stays queued, and after a while it is
 * only shown as stale and stops blocking deploys (a late report can still
 * settle it).
 */
final class DispatchUnconfirmed extends RuntimeException {}
