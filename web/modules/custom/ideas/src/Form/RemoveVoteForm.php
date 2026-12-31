<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The button to take back the vote for an idea.
 */
class RemoveVoteForm extends VoteFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ideas_remove_vote';
  }

  /**
   * {@inheritdoc}
   */
  protected function getButtonText(): TranslatableMarkup {
    return $this->t('Remove vote');
  }

  /**
   * {@inheritdoc}
   */
  protected function changeVote(int $idea_id, int $uid): bool {
    return $this->votes->remove($idea_id, $uid);
  }

}
