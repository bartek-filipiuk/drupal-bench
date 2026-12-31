<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\ideas\Entity\Idea;

/**
 * The button to take back a vote.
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
  protected function getActionUrl(Idea $idea): Url {
    return Url::fromRoute('entity.idea.remove_vote_form', ['idea' => $idea->id()]);
  }

  /**
   * {@inheritdoc}
   */
  protected function getButtonLabel(): TranslatableMarkup {
    return $this->t('Remove vote');
  }

  /**
   * {@inheritdoc}
   */
  protected function changeVote(Idea $idea): bool {
    return $this->votes->remove($idea, $this->currentUser());
  }

}
