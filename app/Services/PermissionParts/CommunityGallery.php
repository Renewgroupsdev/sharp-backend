<?php
// Parts for SHARP Community (a_comms) and Gallery (a_gallery). Defaults equal what each role can do today.
// Action verbs avoid view/create/edit/delete: the front end reads those as the module's own letters.
use App\Services\PermissionTree as P;

$comms = ['super_admin', 'admin', 'ob', 'mentor', 'institution', 'student']; // roles that open SHARP Community
$staff = ['super_admin', 'admin', 'ob'];
// Same lists as the old a_comms create / edit / delete so the screen does not change (the API is wider for create: staff, member, institution; changes are creator-or-staff).
$makers = ['super_admin', 'admin', 'mentor', 'student'];

return [
    'a_comms' => [
        'sub_modules' => [
            P::part('a_comms_groups', 'Chat & announcement groups', 'bi-people', $comms, [
                P::action('a_comms_groups.start', 'Create groups', $makers),
                P::action('a_comms_groups.members', 'Add & remove group members', $makers),
                P::action('a_comms_groups.rename', 'Rename / edit groups', P::ALL),
                P::action('a_comms_groups.remove', 'Delete groups', []),
            ]),
            P::part('a_comms_chat', 'Messages', 'bi-chat-left-text', $comms, [
                P::action('a_comms_chat.send', 'Send messages', $comms),
            ]),
            P::part('a_comms_personal', 'Personal chats', 'bi-person-lines-fill', $comms, [
                P::action('a_comms_personal.start', 'Start a personal chat', $comms),
                P::action('a_comms_personal.review', "Read students' personal chats (read-only)", ['super_admin', 'admin', 'ob', 'mentor', 'institution']),
            ]),
            P::part('a_comms_moderation', 'Moderation', 'bi-shield-check', $staff, [
                P::action('a_comms_moderation.remove', 'Remove any message', $staff),
                P::action('a_comms_moderation.overview', 'Community overview & a person\'s activity', $staff),
            ]),
        ],
    ],
    'a_gallery' => [
        'sub_modules' => [
            P::part('a_gallery_media', 'Photos & videos', 'bi-image', P::EVERYONE, [
                P::action('a_gallery_media.upload', 'Upload photos / videos', $staff),
                P::action('a_gallery_media.details', 'Edit title & details', $staff),
                P::action('a_gallery_media.remove', 'Delete photos / videos', $staff),
            ]),
            P::part('a_gallery_albums', 'Event albums', 'bi-collection', P::EVERYONE, [
                P::action('a_gallery_albums.addto', 'Add to an album', $staff),
                P::action('a_gallery_albums.remove', 'Delete a whole album', $staff),
            ]),
        ],
    ],
];
