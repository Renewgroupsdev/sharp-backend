<?php

namespace App\Http\Controllers\Api\MobileApp\Concerns;

use App\Enums\Role;
use App\Exceptions\MobileApiException;
use App\Models\User;
use App\Support\StudentScope;

/** Who may do what with quizzes, assignments, assessments and their question bank (same rules as the web routes). */
trait AssessmentAccess
{
    /** Staff and mentors author and read the bank; a student only reads published items. */
    protected function isAuthor(User $user): bool
    {
        return in_array($user->role, [...Role::staff(), Role::Mentor], true);
    }

    /** Deleting a quiz, assignment or assessment is for staff; a mentor may not. */
    protected function canDeleteItem(User $user): bool
    {
        return in_array($user->role, Role::staff(), true);
    }

    protected function requireReader(User $user): void
    {
        if (! $this->isAuthor($user) && $user->role !== Role::Student) {
            throw MobileApiException::forbidden();
        }
    }

    protected function requireAuthor(User $user): void
    {
        if (! $this->isAuthor($user)) {
            throw MobileApiException::forbidden();
        }
    }

    /** A mentor changes only the courses they teach (an assessment names its course by title). */
    protected function requireCourseAccess(User $user, ?string $course): void
    {
        if ($user->role === Role::Mentor && ! StudentScope::courseIds($user)->where('c.title', $course)->exists()) {
            throw MobileApiException::forbidden('You can only work on the courses you teach.');
        }
    }
}
