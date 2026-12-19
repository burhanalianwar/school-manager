<?php

namespace App\Chat;

use App\Models\Campus;
use App\Models\Chat\Conversation;
use App\Models\Family;
use App\Models\Section;
use App\Models\SectionSubjectTeacher;
use App\Models\Student;
use App\Models\User;
use App\Notifications\Recipients;
use App\Support\CampusContext;
use App\Support\CampusSections;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Who may message whom. Worked out live from today's class assignments, so a teacher who is moved
 * to another class loses access to the old class's families straight away.
 *
 *  - Teachers: families with a child in a section they teach (class teacher or subject teacher),
 *    class messages to those sections, and other staff.
 *  - School office (chat.office): every family, every section, the shared "School office" inbox —
 *    of their own campus when they are limited to one (an office thread belongs to the family's campus).
 *  - Management (chat.oversee): can also read every teacher–parent conversation of their campus
 *    (parents are told) and reported messages, School office threads included.
 *  - Parents: their children's class and subject teachers, and the School office. Never other parents.
 */
class ChatAccess
{
    public static function enabled(): bool
    {
        return module_enabled('chat');
    }

    public static function isStaff(User $user): bool
    {
        return $user->is_active && $user->family_id === null && $user->can('chat.use');
    }

    public static function isParent(User $user): bool
    {
        return $user->is_active && $user->isParent() && $user->can('portal.parent') && static::parentsReachable();
    }

    /** Can parents open messages at all (parent portal on, portal and messages features on)? */
    public static function parentsReachable(): bool
    {
        return static::enabled() && Recipients::portalOn();
    }

    public static function office(User $user): bool
    {
        return static::isStaff($user) && $user->can('chat.office');
    }

    public static function oversees(User $user): bool
    {
        return static::isStaff($user) && $user->can('chat.oversee');
    }

    /**
     * Campuses whose families this member of staff may deal with as School office / management
     * (null = every campus). Staff limited to a campus get that campus; a teacher with classes in
     * several campuses gets those; staff who still need a campus get none ([]).
     *
     * @return list<int>|null
     */
    public static function campusIdsFor(User $staff): ?array
    {
        if (! Campus::isMulti() || ! CampusContext::restricts($staff)) {
            return null;
        }
        $locked = CampusContext::lockedId($staff);

        return $locked !== null ? [$locked] : CampusContext::teachingCampusIds($staff);
    }

    /**
     * The campuses a family belongs to: the family's own campus and those of its active children.
     * An office thread belongs to these campuses.
     *
     * @return list<int>
     */
    public static function familyCampusIds(int $familyId): array
    {
        $own = Family::query()->whereKey($familyId)->whereNotNull('campus_id')->pluck('campus_id');
        $children = Student::query()->where('family_id', $familyId)->where('status', 'active')->whereNotNull('campus_id')->distinct()->pluck('campus_id');

        return $own->merge($children)->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * Is this family in a campus the member of staff works in (School office / management view)?
     */
    public static function familyInCampusOf(User $staff, int $familyId): bool
    {
        $ids = static::campusIdsFor($staff);

        return $ids === null || array_intersect($ids, static::familyCampusIds($familyId)) !== [];
    }

    /**
     * Ids of the families in these campuses (own campus, or an active child there).
     *
     * @param  list<int>  $campusIds
     * @return Builder<Family>
     */
    protected static function familiesInCampuses(array $campusIds): Builder
    {
        return Family::query()->where(fn (Builder $w) => $w->whereIn('campus_id', $campusIds)
            ->orWhereIn('id', Student::query()->where('status', 'active')->whereIn('campus_id', $campusIds)->select('family_id')))
            ->select('id');
    }

    /**
     * Families a member of staff may message (query of family ids).
     *
     * @return Builder<Student>|Builder<Family>|null null = every family (School office)
     */
    public static function familyIdsQuery(User $staff): ?Builder
    {
        if (static::office($staff)) {
            // Office staff limited to a campus: families of that campus (none for staff without one).
            $campuses = static::campusIdsFor($staff);

            return $campuses === null ? null : static::familiesInCampuses($campuses);
        }

        return Student::query()->where('status', 'active')->whereIn('section_id', $staff->teachingSectionIds())->select('family_id');
    }

    public static function staffCanReachFamily(User $staff, int $familyId): bool
    {
        if (! static::isStaff($staff)) {
            return false;
        }
        $q = static::familyIdsQuery($staff);

        return $q === null ? Family::query()->whereKey($familyId)->exists() : Family::query()->whereKey($familyId)->whereIn('id', $q)->exists();
    }

    /**
     * Sections a member of staff may send a class message to.
     *
     * @return Collection<int, Section>
     */
    public static function broadcastSections(User $staff): Collection
    {
        if (! static::isStaff($staff)) {
            return collect();
        }
        // Sections of the campus chosen in the top bar (always their own campus for locked staff).
        $q = CampusSections::query()->with('schoolClass:id,name,name_ur')->ordered();
        if (($campuses = static::campusIdsFor($staff)) !== null) {
            $q->whereIn('sections.campus_id', $campuses);
        }
        if (! static::office($staff)) {
            $q->whereIn('sections.id', $staff->teachingSectionIds());
        }

        return $q->get();
    }

    /**
     * Teachers a parent may message: class teachers and subject teachers of their children's sections.
     * Each role names the child and, for subject teachers, the subject (null = class teacher).
     *
     * @return Collection<int, array{user: User, roles: non-empty-list<array{child: string, subject: string|null}>}>
     */
    public static function teachersForParent(User $parent): Collection
    {
        if (! static::isParent($parent)) {
            return collect();
        }
        $children = Student::query()->where('family_id', $parent->family_id)->where('status', 'active')->whereNotNull('section_id')
            ->with('section:id,class_id,name,class_teacher_id', 'section.schoolClass:id,name,name_ur')->get();
        $roles = [];
        foreach ($children as $child) {
            if ($child->section?->class_teacher_id) {
                $roles[$child->section->class_teacher_id][] = ['child' => $child->name, 'subject' => null];
            }
        }
        $subjects = SectionSubjectTeacher::query()->whereIn('section_id', $children->pluck('section_id'))->with('subject:id,name')->get();
        foreach ($subjects as $row) {
            foreach ($children->where('section_id', $row->section_id) as $child) {
                $roles[$row->teacher_id][] = ['child' => $child->name, 'subject' => $row->subject->name ?? ''];
            }
        }

        return User::query()->whereIn('id', array_keys($roles))->where('is_active', true)->whereNull('family_id')->orderBy('name')->get()
            ->filter(fn (User $u) => $u->can('chat.use'))
            ->map(fn (User $u) => ['user' => $u, 'roles' => array_values(array_unique($roles[$u->id], SORT_REGULAR))])->values();
    }

    public static function parentCanReachStaff(User $parent, User $staff): bool
    {
        return static::isParent($parent) && static::isStaff($staff)
            && ((static::office($staff) && $parent->family_id !== null && static::staffCanReachFamily($staff, (int) $parent->family_id))
                || static::teachersForParent($parent)->contains(fn ($t) => $t['user']->id === $staff->id));
    }

    // ---------------------------------------------------------------- conversations

    public static function canView(User $user, Conversation $c): bool
    {
        if ($c->isFamily()) {
            if (static::isParent($user)) {
                return $user->family_id === $c->family_id;
            }
            if (! static::isStaff($user)) {
                return false;
            }
            // Management and the School office: only families of their own campus (office threads
            // belong to the family's campus).
            if (static::oversees($user) || ($c->isOffice() && static::office($user))) {
                return static::familyInCampusOf($user, (int) $c->family_id);
            }

            return $c->staff_user_id === $user->id && static::staffCanReachFamily($user, (int) $c->family_id);
        }

        return static::isStaff($user) && in_array($user->id, [$c->staff_user_id, $c->other_user_id], true);
    }

    public static function canSend(User $user, Conversation $c): bool
    {
        if (! static::enabled()) {
            return false;
        }
        if ($c->isFamily()) {
            if (static::isParent($user)) {
                if ($user->family_id !== $c->family_id) {
                    return false;
                }
                if ($c->isOffice()) {
                    return true;
                }
                $staff = $c->staffUser;

                return $staff !== null && static::staffCanReachFamily($staff, (int) $c->family_id);
            }
            if ($c->isOffice()) {
                return static::office($user) && static::familyInCampusOf($user, (int) $c->family_id);
            }

            return $c->staff_user_id === $user->id && static::staffCanReachFamily($user, (int) $c->family_id);
        }
        $other = $user->id === $c->staff_user_id ? $c->otherUser : ($user->id === $c->other_user_id ? $c->staffUser : null);

        return static::isStaff($user) && $other !== null && static::isStaff($other);
    }

    /**
     * Conversations shown in a user's inbox. Management's read-only view of other people's
     * conversations is separate (oversightQuery).
     *
     * @return Builder<Conversation>
     */
    public static function inboxQuery(User $user): Builder
    {
        $q = Conversation::query();
        if (static::isParent($user)) {
            return $q->where('kind', Conversation::FAMILY)->where('family_id', $user->family_id);
        }
        if (! static::isStaff($user)) {
            return $q->whereRaw('1 = 0');
        }
        $families = static::familyIdsQuery($user);

        return $q->where(function (Builder $w) use ($user, $families) {
            $w->where(function (Builder $f) use ($user, $families) {
                $f->where('kind', Conversation::FAMILY)->where('staff_user_id', $user->id);
                if ($families !== null) {
                    $f->whereIn('family_id', $families);
                }
            })->orWhere(fn (Builder $s) => $s->where('kind', Conversation::STAFF)->where(fn ($p) => $p->where('staff_user_id', $user->id)->orWhere('other_user_id', $user->id)));
            if (static::office($user)) {
                $w->orWhere(fn (Builder $o) => $o->where('kind', Conversation::FAMILY)->whereNull('staff_user_id')
                    ->when($families !== null, fn ($x) => $x->whereIn('family_id', $families)));
            }
        });
    }

    /**
     * Every teacher–parent conversation, for management (read-only unless they are the sender),
     * limited to the families of their campus.
     *
     * @return Builder<Conversation>
     */
    public static function oversightQuery(User $user): Builder
    {
        return static::managementQuery($user)->whereNotNull('staff_user_id');
    }

    /**
     * Conversations with a reported message, for management: teacher–parent and School office
     * threads of their campus's families.
     *
     * @return Builder<Conversation>
     */
    public static function reportedQuery(User $user): Builder
    {
        return static::managementQuery($user)->whereHas('messages', fn ($q) => $q->whereNotNull('reported_at'));
    }

    /**
     * @return Builder<Conversation>
     */
    protected static function managementQuery(User $user): Builder
    {
        $q = Conversation::query()->where('kind', Conversation::FAMILY);
        if (! static::oversees($user)) {
            return $q->whereRaw('1 = 0');
        }
        $campuses = static::campusIdsFor($user);

        return $campuses === null ? $q : $q->whereIn('family_id', static::familiesInCampuses($campuses));
    }
}
