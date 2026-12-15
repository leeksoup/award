<?php

declare(strict_types=1);

namespace Drupal\Tests\lms_content_sync\Unit;

use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\lms\Entity\Bundle\CourseInterface;
use Drupal\lms_content_sync\Plugin\SingleContentSyncFieldProcessor\LmsReference;
use Drupal\single_content_sync\ContentExporterInterface;
use Drupal\single_content_sync\ContentImporter;
use Drupal\Tests\UnitTestCase;

/**
 * Tests reference-only courses and compatibility with full lesson payloads.
 *
 * @group lms_content_sync
 */
final class LmsReferenceTest extends UnitTestCase {

  /**
   * Course references retain order, duplicate references, and their data.
   */
  public function testCourseExportDoesNotVisitLessonContent(): void {
    $course = $this->entity(CourseInterface::class, 'group', 'lms_course', 15);
    $lesson_a = $this->entity(FieldableEntityInterface::class, 'lms_lesson', 'lesson', 21);
    $lesson_b = $this->entity(FieldableEntityInterface::class, 'lms_lesson', 'lesson', 10);
    $items = [
      ['target_id' => 21, 'data' => ['required' => TRUE]],
      ['target_id' => 10, 'data' => ['required' => FALSE]],
      ['target_id' => 21, 'data' => ['custom' => 'second appearance']],
    ];
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->willReturnMap([[21, $lesson_a], [10, $lesson_b]]);
    $exporter = $this->createMock(ContentExporterInterface::class);
    $exporter->expects(self::never())->method('doExportToArray');
    $actual = $this->processor($exporter, $this->importer(), $storage)
      ->exportFieldValue($this->field($course, 'lessons', 'lms_lesson', $items));

    self::assertSame([
      ['entity' => ['uuid' => $lesson_a->uuid(), 'entity_type' => 'lms_lesson', 'bundle' => 'lesson'], 'data' => $items[0]['data']],
      ['entity' => ['uuid' => $lesson_b->uuid(), 'entity_type' => 'lms_lesson', 'bundle' => 'lesson'], 'data' => $items[1]['data']],
      ['entity' => ['uuid' => $lesson_a->uuid(), 'entity_type' => 'lms_lesson', 'bundle' => 'lesson'], 'data' => $items[2]['data']],
    ], $actual);
    foreach ($actual as $item) {
      self::assertFalse($this->importer()->isFullEntity($item['entity']));
    }
  }

  /**
   * Full exports remain available outside a course's lessons field.
   *
   * @dataProvider fullExportCases
   */
  public function testOtherReferencesKeepFullPayloads(string $parent_interface, string $entity_type, string $bundle, string $field_name, string $target_type): void {
    $parent = $this->entity($parent_interface, $entity_type, $bundle, 1);
    $child = $this->entity(FieldableEntityInterface::class, $target_type, 'test', 2);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->with(2)->willReturn($child);
    $payload = [
      'uuid' => $child->uuid(), 'entity_type' => $target_type,
      'base_fields' => ['langcode' => 'en'], 'custom_fields' => ['body' => 'Keep full content'],
    ];
    $exporter = $this->createMock(ContentExporterInterface::class);
    $exporter->expects(self::once())->method('doExportToArray')->with($child)->willReturn($payload);
    $actual = $this->processor($exporter, $this->importer(), $storage)
      ->exportFieldValue($this->field($parent, $field_name, $target_type, [['target_id' => 2, 'data' => ['max_score' => 10]]]));
    self::assertSame([['entity' => $payload, 'data' => ['max_score' => 10]]], $actual);
  }

  /**
   * Non-course references must not be reduced to course lesson references.
   */
  public static function fullExportCases(): array {
    return [
      'standalone lesson activities' => [FieldableEntityInterface::class, 'lms_lesson', 'lesson', 'activities', 'lms_activity'],
      'another course field' => [CourseInterface::class, 'group', 'lms_course', 'related_lessons', 'lms_lesson'],
      'another entity lessons field' => [FieldableEntityInterface::class, 'group', 'another_group', 'lessons', 'lms_lesson'],
    ];
  }

  /**
   * Destination IDs differ; UUID resolution must not import lesson content.
   */
  public function testCourseImportResolvesExistingLessonsByUuid(): void {
    $course = $this->entity(CourseInterface::class, 'group', 'lms_course', 15);
    $lesson_a = $this->entity(FieldableEntityInterface::class, 'lms_lesson', 'lesson', 900);
    $lesson_b = $this->entity(FieldableEntityInterface::class, 'lms_lesson', 'lesson', 700);
    $repository = $this->repository();
    $repository->method('loadEntityByUuid')->willReturnMap([
      ['lms_lesson', 'source-lesson-a', $lesson_a],
      ['lms_lesson', 'source-lesson-b', $lesson_b],
    ]);
    $importer = $this->importer();
    $importer->expects(self::never())->method('doImport');
    $course->expects(self::once())->method('set')->with('lessons', [
      ['target_id' => 900, 'data' => ['required' => TRUE]],
      ['target_id' => 700, 'data' => ['required' => FALSE]],
    ]);
    $this->processor($this->createMock(ContentExporterInterface::class), $importer, NULL, $repository)
      ->importFieldValue($course, 'lessons', [
        ['entity' => ['uuid' => 'source-lesson-a', 'entity_type' => 'lms_lesson', 'bundle' => 'lesson'], 'data' => ['required' => TRUE]],
        ['entity' => ['uuid' => 'source-lesson-b', 'entity_type' => 'lms_lesson', 'bundle' => 'lesson'], 'data' => ['required' => FALSE]],
      ]);
  }

  /**
   * Missing lessons fail before replacing the destination's lesson list.
   */
  public function testMissingLessonImportDoesNotCreatePlaceholder(): void {
    $course = $this->entity(CourseInterface::class, 'group', 'lms_course', 15);
    $course->expects(self::never())->method('set');
    $repository = $this->repository();
    $repository->method('loadEntityByUuid')->willReturn(NULL);
    $importer = $this->importer();
    $importer->expects(self::never())->method('doImport');
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('Cannot import lessons item 0: lms_lesson missing-lesson is missing.');
    $this->processor($this->createMock(ContentExporterInterface::class), $importer, NULL, $repository)
      ->importFieldValue($course, 'lessons', [
        ['entity' => ['uuid' => 'missing-lesson', 'entity_type' => 'lms_lesson'], 'data' => []],
      ]);
  }

  /**
   * Missing source references still fail instead of being silently skipped.
   */
  public function testMissingSourceLessonExportFails(): void {
    $course = $this->entity(CourseInterface::class, 'group', 'lms_course', 15);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->willReturn(NULL);
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('Cannot export group 15: lessons item 0 references missing lms_lesson 404.');
    $this->processor($this->createMock(ContentExporterInterface::class), $this->importer(), $storage)
      ->exportFieldValue($this->field($course, 'lessons', 'lms_lesson', [['target_id' => 404, 'data' => []]]));
  }

  /**
   * Older hierarchical course exports continue using full entity import.
   */
  public function testLegacyHierarchicalCourseImport(): void {
    $course = $this->entity(CourseInterface::class, 'group', 'lms_course', 15);
    $lesson = $this->entity(FieldableEntityInterface::class, 'lms_lesson', 'lesson', 80);
    $payload = ['uuid' => 'legacy-lesson', 'entity_type' => 'lms_lesson', 'base_fields' => [], 'custom_fields' => []];
    $importer = $this->importer();
    $importer->expects(self::once())->method('doImport')->with($payload)->willReturn($lesson);
    $course->expects(self::once())->method('set')->with('lessons', [['target_id' => 80, 'data' => []]]);
    $this->processor($this->createMock(ContentExporterInterface::class), $importer)
      ->importFieldValue($course, 'lessons', [['entity' => $payload, 'data' => []]]);
  }

  /**
   * Builds a processor with real full-entity detection and mocked persistence.
   */
  private function processor(ContentExporterInterface $exporter, ContentImporter $importer, ?EntityStorageInterface $storage = NULL, ?EntityRepositoryInterface $repository = NULL): LmsReference {
    $manager = $this->createMock(EntityTypeManagerInterface::class);
    if ($storage) {
      $manager->method('getStorage')->willReturn($storage);
    }
    return new LmsReference([], 'lms_reference', [], $exporter, $importer, $repository ?? $this->repository(), $manager);
  }

  /**
   * Leaves the upstream isFullEntity() implementation intact.
   */
  private function importer(): ContentImporter {
    return $this->getMockBuilder(ContentImporter::class)
      ->disableOriginalConstructor()->onlyMethods(['doImport'])->getMock();
  }

  /**
   * Returns source entities unchanged when selecting the export language.
   */
  private function repository(): EntityRepositoryInterface {
    $repository = $this->createMock(EntityRepositoryInterface::class);
    $repository->method('getTranslationFromContext')->willReturnCallback(static fn ($entity) => $entity);
    return $repository;
  }

  /**
   * Builds a source or destination entity with stable identifying properties.
   */
  private function entity(string $interface, string $type, string $bundle, int $id): FieldableEntityInterface {
    $entity = $this->createMock($interface);
    $entity->method('id')->willReturn($id);
    $entity->method('uuid')->willReturn(sprintf('00000000-0000-4000-8000-%012d', $id));
    $entity->method('getEntityTypeId')->willReturn($type);
    $entity->method('bundle')->willReturn($bundle);
    if ($entity instanceof CourseInterface) {
      $definition = $this->createMock(FieldDefinitionInterface::class);
      $definition->method('getSetting')->with('target_type')->willReturn('lms_lesson');
      $entity->method('getFieldDefinition')->with('lessons')->willReturn($definition);
    }
    $language = $this->createMock(LanguageInterface::class);
    $language->method('getId')->willReturn('en');
    $entity->method('language')->willReturn($language);
    return $entity;
  }

  /**
   * Builds an LMS reference field without a live entity database.
   */
  private function field(FieldableEntityInterface $entity, string $name, string $target_type, array $items): FieldItemListInterface {
    $definition = $this->createMock(FieldDefinitionInterface::class);
    $definition->method('getSetting')->with('target_type')->willReturn($target_type);
    $field = $this->createMock(FieldItemListInterface::class);
    $field->method('getFieldDefinition')->willReturn($definition);
    $field->method('getEntity')->willReturn($entity);
    $field->method('getName')->willReturn($name);
    $field->method('getValue')->willReturn($items);
    return $field;
  }

}
