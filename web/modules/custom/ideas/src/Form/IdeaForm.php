<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\ideas\Idea;
use Drupal\ideas\IdeaStorage;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Adds or edits an idea.
 */
final class IdeaForm extends FormBase {

  public function __construct(
    protected IdeaStorage $storage,
  ) {}

  /**
   * Checks edit access for the current route.
   */
  public function access(int $id, AccountInterface $account): AccessResultInterface {
    return AccessResult::allowedIf($this->storage->load($id)?->canEdit($account) ?? FALSE)
      ->cachePerUser()->cachePerPermissions()->addCacheTags(["ideas:$id"]);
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
  public function buildForm(array $form, FormStateInterface $form_state, ?int $id = NULL): array {
    $idea = $id === NULL ? NULL : $this->storage->load($id);
    if ($id !== NULL && !$idea?->canEdit($this->currentUser())) {
      throw new AccessDeniedHttpException();
    }
    $form_state->set('id', $id);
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
        '#options' => Idea::statuses(),
        '#default_value' => $idea->status,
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
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $id = $form_state->get('id');
    $account = $this->currentUser();
    $title = $form_state->getValue('title');
    $description = $form_state->getValue('description');
    if ($id === NULL) {
      $id = $this->storage->create((int) $account->id(), $title, $description);
    }
    else {
      $status = $form_state->getValue('status');
      $published = (bool) $form_state->getValue('published');
      if (!$this->storage->edit($id, $account, $title, $description, $status, $published)) {
        throw new AccessDeniedHttpException();
      }
    }
    $form_state->setRedirect('ideas.view', ['id' => $id]);
  }

}
