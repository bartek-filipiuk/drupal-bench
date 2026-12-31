<?php

declare(strict_types=1);

namespace Drupal\ideas\Form;

use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\Tags;
use Drupal\Core\Entity\EntityReferenceSelection\SelectionInterface;
use Drupal\Core\Entity\EntityReferenceSelection\SelectionPluginManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\ideas\Entity\Idea;
use Drupal\ideas\IdeaVoting;

/**
 * The form to merge an idea into another one.
 */
class MergeForm extends FormBase {

  /**
   * How many ideas the message about an ambiguous title lists.
   */
  private const int MAX_CHOICES = 5;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected IdeaVoting $voting,
    protected SelectionPluginManagerInterface $selectionManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ideas_merge_form';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param \Drupal\ideas\Entity\Idea|null $idea
   *   The idea to merge.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?Idea $idea = NULL): array {
    assert($idea !== NULL);
    $form_state->set('idea', $idea);
    $form['help'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('The votes for %title move to the idea you choose, and its address leads there. This cannot be undone.', ['%title' => $idea->label()]),
    ];
    $form['merge_into'] = [
      '#type' => 'entity_autocomplete',
      '#title' => $this->t('Merge into'),
      '#description' => $this->t('The title or the number of the idea.'),
      '#required' => TRUE,
      // The default is shorter than a title can be.
      '#maxlength' => 1024,
      '#target_type' => 'idea',
      '#selection_handler' => 'ideas_merge_target',
      '#selection_settings' => ['entity' => $idea],
      // Instead of the validation of core, which takes a number for a title,
      // and a title that ends in a number in parentheses for that number.
      '#element_validate' => ['::validateTarget'],
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Merge'),
      '#button_type' => 'primary',
    ];
    return $form;
  }

  /**
   * Finds the idea that was typed: by its id, its title, or `Title (id)`.
   *
   * @param array<string, mixed> $element
   *   The form element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function validateTarget(array $element, FormStateInterface $form_state): void {
    $input = trim((string) $element['#value']);
    if ($input === '') {
      // The field is required, which core has checked.
      return;
    }
    $selection = $this->selectionManager->getInstance($element['#selection_settings'] + [
      'target_type' => $element['#target_type'],
      'handler' => $element['#selection_handler'],
    ]);
    assert($selection instanceof SelectionInterface);

    // The ideas that the input can mean: their titles keyed by id.
    if (ctype_digit($input)) {
      $found = array_fill_keys($selection->validateReferenceableEntities([(int) $input]), '');
    }
    else {
      $titles = array_map(Html::decodeEntities(...), $selection->getReferenceableEntities($input, '=', self::MAX_CHOICES + 1)['idea'] ?? []);
      // MySQL and MariaDB ignore accents, and a merge cannot be undone.
      $found = $this->findByTitleAndId($input, $selection)
        + array_filter($titles, fn (string $title): bool => $this->normalize($title) === $this->normalize($input));
    }

    if (!$found) {
      $form_state->setError($element, $this->t('There is no other idea %input to merge into.', ['%input' => $input]));
      return;
    }
    if (count($found) > 1) {
      $choices = [];
      foreach (array_slice($found, 0, self::MAX_CHOICES, TRUE) as $id => $title) {
        $choices[] = "\"$title ($id)\"";
      }
      if (count($found) > self::MAX_CHOICES) {
        $choices[] = '…';
      }
      $form_state->setError($element, $this->t('%input can mean several ideas: %choices. Enter only the number of the idea, which is the last one in parentheses.', [
        '%input' => $input,
        '%choices' => implode(', ', $choices),
      ]));
      return;
    }
    $form_state->setValueForElement($element, array_key_first($found));
  }

  /**
   * Finds the idea of `Title (id)`, typed or as the suggestions write it.
   *
   * The title has to be the one of that idea: a merge cannot be undone, and a
   * title can end in a number in parentheses itself.
   *
   * @return array<int, string>
   *   The title keyed by the id, or nothing.
   *
   * @see \Drupal\Core\Entity\EntityAutocompleteMatcher::getMatches()
   */
  private function findByTitleAndId(string $input, SelectionInterface $selection): array {
    if (!preg_match('/\((\d+)\)"?$/', $input, $matches)) {
      return [];
    }
    $id = (int) $matches[1];
    if (!$selection->validateReferenceableEntities([$id])) {
      return [];
    }
    $title = (string) $this->entityTypeManager->getStorage('idea')->load($id)?->label();
    // The suggestions put quotes around a title with a comma or a quote.
    $expected = $this->normalize("$title ($id)");
    return in_array($this->normalize($input), [$expected, Tags::encode($expected)], TRUE) ? [$id => $title] : [];
  }

  /**
   * Prepares a title for comparison: white space and case do not matter.
   *
   * The suggestions change white space, and the search by title ignores case.
   */
  private function normalize(string $text): string {
    return mb_strtolower(trim((string) preg_replace('/\s+/', ' ', str_replace("\n", '', $text))));
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $idea = $form_state->get('idea');
    assert($idea instanceof Idea);
    $target_id = (int) $form_state->getValue('merge_into');
    if ($this->voting->merge((int) $idea->id(), $target_id)) {
      $this->messenger()->addStatus($this->t('%title has been merged into this idea.', ['%title' => $idea->label()]));
      $form_state->setRedirect('entity.idea.canonical', ['idea' => $target_id]);
      return;
    }
    // Somebody else has merged one of the two since the validation.
    $this->messenger()->addError($this->t('The ideas have not been merged, because one of them has changed meanwhile.'));
    $form_state->setRedirectUrl($idea->toUrl());
  }

}
