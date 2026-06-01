<?php


namespace Drupal\group_user_create\Access;


use Drupal\Core\Access\AccessResult;
use Drupal\Core\Session\AccountInterface;
use Drupal\group\Entity\GroupInterface;
use Symfony\Component\HttpFoundation\Request;


class GroupUserCreateAccessCheck
{

  /**
   * Route _custom_access callback.
   */
  public function access(GroupInterface $group): AccessResult
  {
    // Get the current user.
    $current_user = \Drupal::currentUser();

    // Get the group member for the current user.
    $member = $group->getMember($current_user);

    // Log membership status and roles.
    if (!$member) {
      $is_group_admin = FALSE;
    } else {
      // Get role IDs from GroupRole objects.
      $roles = array_map(function ($role) {
        return $role instanceof \Drupal\group\Entity\GroupRole ? $role->id() : $role;
      }, $member->getRoles());
      // Check if the user has the 'organisation-admin' role.
      $is_group_admin = in_array('organisation-admin', $roles);
    }

    // Return access result.
    return AccessResult::allowedIf($is_group_admin)
      ->addCacheableDependency($group)
      ->cachePerUser();
  }
}
