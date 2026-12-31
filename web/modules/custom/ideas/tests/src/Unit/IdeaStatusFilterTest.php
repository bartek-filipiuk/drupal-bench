<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Unit;

use Drupal\ideas\Entity\Idea;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests Idea::parseStatusFilter() whitelist normalization.
 */
#[Group('ideas')]
final class IdeaStatusFilterTest extends UnitTestCase {

  /**
   * Tests status query filter parsing across valid, empty, and hostile inputs.
   */
  #[DataProvider('provideStatusFilterInputs')]
  public function testParseStatusFilter(?string $raw, array $expected): void {
    $this->assertSame($expected, Idea::parseStatusFilter($raw));
  }

  /**
   * Data provider for ::testParseStatusFilter().
   *
   * @return array<string, array{0: ?string, 1: array{active: bool, status: ?string}}>
   *   Test cases keyed by description.
   */
  public static function provideStatusFilterInputs(): array {
    return [
      'null input means no filter' => [
        NULL,
        ['active' => FALSE, 'status' => NULL],
      ],
      'empty string means no filter' => [
        '',
        ['active' => FALSE, 'status' => NULL],
      ],
      'spaces only means no filter' => [
        '   ',
        ['active' => FALSE, 'status' => NULL],
      ],
      'tabs and newlines mean no filter' => [
        "\t\r\n ",
        ['active' => FALSE, 'status' => NULL],
      ],
      'lowercase open' => [
        'open',
        ['active' => TRUE, 'status' => 'open'],
      ],
      'lowercase planned' => [
        'planned',
        ['active' => TRUE, 'status' => 'planned'],
      ],
      'lowercase done' => [
        'done',
        ['active' => TRUE, 'status' => 'done'],
      ],
      'lowercase declined' => [
        'declined',
        ['active' => TRUE, 'status' => 'declined'],
      ],
      'uppercase OPEN' => [
        'OPEN',
        ['active' => TRUE, 'status' => 'open'],
      ],
      'uppercase PLANNED' => [
        'PLANNED',
        ['active' => TRUE, 'status' => 'planned'],
      ],
      'uppercase DONE' => [
        'DONE',
        ['active' => TRUE, 'status' => 'done'],
      ],
      'uppercase DECLINED' => [
        'DECLINED',
        ['active' => TRUE, 'status' => 'declined'],
      ],
      'mixed case with surrounding whitespace' => [
        "  PlAnNeD\t",
        ['active' => TRUE, 'status' => 'planned'],
      ],
      'unknown status word' => [
        'bogus',
        ['active' => TRUE, 'status' => NULL],
      ],
      'numeric string' => [
        '0',
        ['active' => TRUE, 'status' => NULL],
      ],
      'sql injection payload' => [
        "open' OR '1'='1",
        ['active' => TRUE, 'status' => NULL],
      ],
      'sql statement termination payload' => [
        'open; DROP TABLE idea;--',
        ['active' => TRUE, 'status' => NULL],
      ],
      'xss payload' => [
        '<script>alert(1)</script>',
        ['active' => TRUE, 'status' => NULL],
      ],
    ];
  }

}
