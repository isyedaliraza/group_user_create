<?php

namespace Drupal\group_user_create\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\user\Entity\User;
use Drupal\group\Entity\GroupInterface;
use Drupal\Core\Url;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

class GroupCreateAndAddUserForm extends FormBase
{
  /**
   * The messenger service.
   *
   * @var \Drupal\Core\Messenger\MessengerInterface
   */
  protected $messenger;

  /**
   * The group entity from the route.
   *
   * @var \Drupal\group\Entity\GroupInterface
   */
  protected $group;

  /**
   * Constructs a new GroupCreateAndAddUserForm.
   *
   * @param \Drupal\Core\Messenger\MessengerInterface $messenger
   *   The messenger service.
   */
  public function __construct(MessengerInterface $messenger)
  {
    $this->messenger = $messenger;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container)
  {
    return new static(
      $container->get('messenger')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId()
  {
    return 'group_user_create_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state)
  {
    // Retrieve the group from route parameters.
    $group = \Drupal::routeMatch()->getParameter('group');
    if ($group instanceof GroupInterface) {
      $this->group = $group;
    } else {
      throw new \InvalidArgumentException('Group parameter missing or invalid.');
    }

    $form['description'] = [
      '#markup' => '<p>Create a site user and add them as a member of this group.</p>',
    ];

    $form['mail'] = [
      '#type' => 'email',
      '#title' => $this->t('Email'),
      '#required' => TRUE,
      '#description' => $this->t('The email address will be used for login. A unique username will be auto-generated.'),
    ];

    $form['status'] = [
      '#type' => 'radios',
      '#title' => $this->t('Account status'),
      '#default_value' => 1,
      '#options' => [
        1 => $this->t('Active'),
        0 => $this->t('Blocked'),
      ],
    ];

    $form['send_reset'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Send password reset email'),
      '#default_value' => TRUE,
      '#states' => [
        'invisible' => [
          ':input[name="status"]' => ['value' => 0],
        ],
      ],
    ];

    // Optional: Allow selecting group role(s) to grant upon adding.
    $role_options = [];
    foreach ($this->group->getGroupType()->getRoles() as $role) {
      if ($role->isInternal()) {
        continue;
      }
      $role_options[$role->id()] = $role->label();
    }
    if (!empty($role_options)) {
      $form['group_roles'] = [
        '#type' => 'checkboxes',
        '#title' => $this->t('Group roles to assign'),
        '#options' => $role_options,
        '#description' => $this->t('Optional.'),
      ];
    }

    $form['actions']['#type'] = 'actions';
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Create user and add to group'),
      '#button_type' => 'primary',
    ];

    $form['#cache'] = ['max-age' => 0];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state)
  {
    $mail = trim((string) $form_state->getValue('mail'));
    $existing_users = \Drupal::entityTypeManager()->getStorage('user')->loadByProperties(['mail' => $mail]);
    if (!empty($existing_users)) {
      $form_state->setErrorByName('mail', $this->t('A user with this email already exists. Use the Add existing member action instead.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state)
  {
    $group = $this->group;

    $mail = trim((string) $form_state->getValue('mail'));

    // Auto-generate a unique username from the email.
    [$prefix] = explode('@', $mail, 2);
    $base = preg_replace('/[^a-z0-9_]+/i', '_', strtolower($prefix));
    $name = $this->uniqueUsername($base);

    $status = (int) $form_state->getValue('status');
    $send_reset = (bool) $form_state->getValue('send_reset');

    // Create the Drupal user with a random password.
    $random = new \Drupal\Component\Utility\Random();
    $user = User::create([
      'name' => $name,
      'mail' => $mail,
      'status' => $status,
      'init' => $mail,
      'pass' => $random->string(16),
    ]);
    $user->enforceIsNew();
    $user->save();

    // Add as group member with optional roles.
    $values = [];
    $selected_roles = array_filter((array) $form_state->getValue('group_roles'));
    if ($selected_roles) {
      $values['group_roles'] = array_values($selected_roles);
    }
    $group->addMember($user, $values);

    // Send a one-time login link if requested and user is active.
    if ($send_reset && $status === 1) {
      try {
        // Generate a one-time login URL.
        $reset_url = user_pass_reset_url($user);

        // Prepare email parameters with plain text body.
        $site_name = \Drupal::config('system.site')->get('name');
        $site_mail = \Drupal::config('system.site')->get('mail') ?: 'no-reply@' . \Drupal::request()->getHost();
        $subject = "Your new account on $site_name";
        $body = "Hello,\n\nAn account was created for you with the email $mail. Use this one-time login link to set your password:\n$reset_url\n\nThis link will expire automatically.";

        $params = [
          'subject' => $subject,
          'body' => [$body],
          'from' => $site_mail,
          'headers' => [
            'Content-Type' => 'text/plain; charset=UTF-8',
          ],
        ];

        // Write full email body to a file to avoid watchdog truncation.
        $log_file = \Drupal::service('file_system')->realpath('public://group_user_create_email.log');
        file_put_contents($log_file, "Email for user {$user->id()} at " . date('Y-m-d H:i:s') . ":\nSubject: $subject\nFrom: $site_mail\nTo: $mail\nBody:\n$body\n\n", FILE_APPEND);

        // Send the email using the mail manager.
        $mail_manager = \Drupal::service('plugin.manager.mail');
        $result = $mail_manager->mail(
          'group_user_create',
          'notify_new_user',
          $mail,
          $user->getPreferredLangcode(),
          $params,
          $site_mail,
          TRUE
        );

        if ($result['result'] !== TRUE) {
          $this->messenger()->addWarning($this->t('Failed to send password reset email for %mail.', ['%mail' => $mail]));
        }
      } catch (\Exception $e) {
        $this->messenger()->addWarning($this->t('An error occurred while sending the password reset email for %mail.', ['%mail' => $mail]));
      }
    }

    $this->messenger()->addStatus($this->t('Created user with email %mail and added to %group.', [
      '%mail' => $mail,
      '%group' => $group->label(),
    ]));

    // Redirect to the group members list using the correct route.
    $form_state->setRedirect('view.group_members.page_1', ['group' => $group->id()]);
  }

  /**
   * Generate a unique username with incremental suffix if needed.
   */
  protected function uniqueUsername(string $base): string
  {
    $candidate = $base;
    $i = 0;
    while (user_load_by_name($candidate)) {
      $i++;
      $candidate = $base . '_' . $i;
    }
    return $candidate;
  }
}
