<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The button to take a vote back.
 */
class RemoveVoteForm extends VoteForm {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ideas_remove_vote_form';
  }

  /**
   * {@inheritdoc}
   */
  protected function buttonLabel(): TranslatableMarkup {
    return $this->t('Remove vote');
  }

  /**
   * {@inheritdoc}
   */
  protected function changeVote(int $idea_id, int $uid): bool {
    return $this->votes->remove($idea_id, $uid);
  }

}
