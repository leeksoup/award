<?php

declare(strict_types=1);

namespace Drupal\lms_content_sync\Plugin\SingleContentSyncBaseFieldsProcessor;

use Drupal\lms_content_sync\LmsBaseFieldsProcessor;

/**
 * Exports Groups, including LMS courses, with an importable language code.
 *
 * @SingleContentSyncBaseFieldsProcessor(
 *   id = "group",
 *   label = @Translation("Group base fields processor"),
 *   entity_type = "group",
 * )
 */
final class Group extends LmsBaseFieldsProcessor {

}
