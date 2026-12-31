<?php

declare(strict_types=1);

namespace Drupal\Tests\ideas\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests merging duplicates.
 */
#[Group('ideas')]
#[RunTestsInSeparateProcesses]
class IdeaMergeTest extends IdeasKernelTestBase {

  /**
   * Tests merging with the form.
   */
  public function testMergeForm(): void {
    $source = $this->createIdea('Duplicate');
    $target = $this->createIdea('Original');
    $twin = $this->createIdea('original');
    $this->createIdea('Hidden', ['status' => 0]);
    $this->vote($source, $this->author, $this->member);
    $this->vote($target, $this->member, $this->moderator);

    $path = '/ideas/' . $source->id();
    foreach ([NULL, $this->author, $this->member] as $account) {
      $this->visitAs($account, $path . '/merge', 403);
    }
    $this->visitAs($this->moderator, $path . '/merge');
    $options = $this->assertSession()->selectExists('Merge into')->findAll('css', 'option');
    $labels = array_map(static fn ($option): string => $option->getText(), $options);
    // The same titles can be told apart, and the idea itself is not offered.
    $this->assertSame(['- Select -', "Original ({$target->id()})", "original ({$twin->id()})", 'Hidden'], $labels);

    $this->submitForm([], 'Merge');
    $this->assertSession()->pageTextContains('Merge into field is required.');
    $this->submitForm(['Merge into' => $target->id()], 'Merge');
    $this->assertStringEndsWith('/ideas/' . $target->id(), $this->getUrl());
    $this->assertVotesShown(3, $target);
    $this->assertSame(0, $this->votes()->count((int) $source->id()));

    $this->visitAs(NULL, '/ideas');
    $this->assertSame(['Original', 'original'], $this->getBoardTitles());
    foreach ([NULL, $this->author, $this->moderator] as $account) {
      $this->visitAs($account, $path);
      $this->assertStringEndsWith('/ideas/' . $target->id(), $this->getUrl());
    }

    // The merged idea is out of the game.
    $this->assertFalse($this->votes()->add((int) $source->id(), (int) $this->member->id()));
    $this->visitAs($this->author, $path . '/edit', 403);
    $this->visitAs($this->moderator, $path . '/edit');
    $this->visitAs($this->moderator, $path . '/merge', 403);
    $this->visitAs($this->moderator, '/ideas/' . $target->id() . '/merge');
    $this->assertSession()->optionNotExists('Merge into', (string) $source->id());
  }

  /**
   * Tests that an idea can be merged several times in a row.
   */
  public function testChain(): void {
    [$a, $b, $c, $d] = array_map($this->createIdea(...), ['A', 'B', 'C', 'D']);
    $this->vote($a, $this->author);
    $this->vote($b, $this->member);
    $this->assertTrue($this->merge($a, $b));
    $this->assertTrue($this->merge($b, $c));
    $this->assertTrue($this->merge($c, $d));
    foreach ([$a, $b, $c] as $idea) {
      $this->visitAs(NULL, '/ideas/' . $idea->id());
      $this->assertStringEndsWith('/ideas/' . $d->id(), $this->getUrl());
      $this->assertVotesShown(2, $d);
    }

    // No loops.
    $this->assertFalse($this->merge($d, $a));
    $this->assertFalse($this->merge($a, $d));
    $this->assertFalse($this->merge($d, $d));

    // The address does not depend on the ideas in between.
    $this->reload($b)->delete();
    $this->visitAs(NULL, '/ideas/' . $a->id());
    $this->assertStringEndsWith('/ideas/' . $d->id(), $this->getUrl());
  }

  /**
   * Tests that merging does not show hidden ideas to anybody.
   */
  public function testHidden(): void {
    $source = $this->createIdea('Visible');
    $target = $this->createIdea('Secret plan', ['status' => 0]);
    $this->assertTrue($this->merge($source, $target));
    $this->visitAs($this->author, '/ideas/' . $source->id(), 403);
    $this->assertSession()->responseNotContains('Secret plan');
    $this->visitAs($this->moderator, '/ideas/' . $source->id());
    $this->assertSession()->responseContains('Secret plan');

    $hidden = $this->createIdea('Hidden', ['status' => 0]);
    $public = $this->createIdea('Public');
    $this->assertTrue($this->merge($hidden, $public));
    $this->visitAs($this->author, '/ideas/' . $hidden->id(), 403);
    $this->visitAs($this->moderator, '/ideas/' . $hidden->id());
    $this->assertStringEndsWith('/ideas/' . $public->id(), $this->getUrl());
  }

}
