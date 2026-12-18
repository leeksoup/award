<?php

declare(strict_types=1);

namespace Drupal\commerce_lms_entitlements;

/** Identifies a harmless repeat cancellation of a confirmed cancelled purchase. */
final class SubscriptionAlreadyCancelledException extends \DomainException {}
