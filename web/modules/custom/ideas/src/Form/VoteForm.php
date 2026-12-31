<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The button to vote for an idea.
 */
class VoteForm extends VoteFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ideas_vote';
  }

  /**
   * {@inheritdoc}
   */
  protected function getButtonText(): TranslatableMarkup {
    return $this->t('Vote');
  }

  /**
   * {@inheritdoc}
   */
  protected function changeVote(int $idea_id, int $uid): bool {
    return $this->votes->add($idea_id, $uid);
  }

}
