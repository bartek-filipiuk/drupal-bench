<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\ideas\Idea;
use Drupal\ideas\IdeaStorage;
use Drupal\ideas\Status;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Creates ideas and edits the fields available to the current user.
 */
final class IdeaForm extends FormBase {

  public function __construct(protected IdeaStorage $storage) {}

  /**
   * Checks access to the edit route.
   */
  public function access(Idea $idea, AccountInterface $account): AccessResult {
    return AccessResult::allowedIf($idea->canEdit($account))
      ->cachePerUser()->cachePerPermissions()->addCacheTags(['ideas:' . $idea->id]);
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ideas_idea_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?Idea $idea = NULL): array {
    $form_state->set('idea_id', $idea?->id);
    $form['title'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Title'),
      '#required' => TRUE,
      '#maxlength' => 255,
      '#default_value' => $idea?->title,
    ];
    $form['description'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Description'),
      '#required' => TRUE,
      '#default_value' => $idea?->description,
    ];
    if ($idea && $this->currentUser()->hasPermission('administer ideas')) {
      $form['status'] = [
        '#type' => 'select',
        '#title' => $this->t('Status'),
        '#options' => Status::options(),
        '#default_value' => $idea->status->value,
        '#required' => TRUE,
      ];
      $form['published'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Published'),
        '#default_value' => $idea->published,
      ];
    }
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['save'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save'),
      '#button_type' => 'primary',
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $id = $form_state->get('idea_id');
    $account = $this->currentUser();
    $title = trim($form_state->getValue('title'));
    $description = trim($form_state->getValue('description'));
    if ($id === NULL) {
      $id = $this->storage->create($account, $title, $description);
    }
    else {
      $status = isset($form['status']) ? Status::from($form_state->getValue('status')) : NULL;
      $published = isset($form['published']) ? (bool) $form_state->getValue('published') : NULL;
      if (!$this->storage->edit($id, $account, $title, $description, $status, $published)) {
        throw new AccessDeniedHttpException();
      }
    }
    $form_state->setRedirect('ideas.view', ['idea' => $id]);
  }

}
