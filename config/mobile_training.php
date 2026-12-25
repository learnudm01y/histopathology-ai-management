<?php

/*
 * Mobile Training: the small tissue classifier for the offline phone app.
 *
 * The training runs on a rented GPU machine. Every minute the portal reads its state over SSH with
 * a key that can run one read-only command there, and keeps it in training_runs. The page only
 * reads; it cannot start, stop or change a training.
 */
return [
    'project'  => 'mobile-training',
    'pod_id'   => env('MOBILE_TRAINING_POD_ID'),
    'ssh_key'  => env('MOBILE_TRAINING_SSH_KEY', '/etc/histo-mobile-training/id_ed25519'),
    'ssh_user' => env('MOBILE_TRAINING_SSH_USER', 'root'),
    'repeats'  => 3,           // every experiment is trained this many times, from different random starts
    'stale_after_minutes' => 5,

    'experiments' => [
        'exp0_64px_112um' => [
            'title' => 'Current recipe',
            'images' => 100000,
            'about' => 'The method of the model now in the app, wide view (112 µm), 64 px input.',
        ],
        'exp0b_64px_64um' => [
            'title' => 'Reference',
            'images' => 100000,
            'about' => 'Same method, narrower view (64 µm), 64 px input. New versions are compared with this one.',
        ],
        'exp1_128px_64um' => [
            'title' => 'Sharper input',
            'images' => 100000,
            'about' => 'The reference with a 128 px input.',
        ],
        'exp5_more_data' => [
            'title' => 'More training data',
            'images' => 660000,
            'about' => 'Sharper input, plus 560,000 more training images of eight tissues.',
            'caution' => 'The added images come from the same hospital as the validation set, and 47 validation '
                . 'images were found among them. A high score here does not show that the model works in other '
                . 'hospitals. Only the final test can show that. On images from the other source it answers almost '
                . 'everything and goes over the 2% error limit, so it is not ready for the app.',
        ],
        // Round 2. Versions 7 to 10 see 200,000 images per round, half from each source.
        'exp6_four_blocks' => [
            'title' => 'Wider context',
            'images' => 100000,
            'about' => 'Sharper input with one more layer, so the model sees more of the tissue around each point.',
        ],
        'exp1b_128px_112um' => [
            'title' => 'Wider view',
            'images' => 100000,
            'about' => 'Sharper input over a wide view (112 µm). For understanding only: it cannot be chosen for the app.',
        ],
        'exp7_even_sources' => [
            'title' => 'Even sources',
            'images' => 660000,
            'about' => 'More training data, with half of the images from each source.',
            'caution' => 'The added images come from the same hospital as the Stanford images, so that score is optimistic.',
        ],
        'exp8_no_fct' => [
            'title' => 'Even sources, one stroma source',
            'images' => 590000,
            'about' => 'Even sources without the stroma images of the added hospital.',
            'caution' => 'The added images come from the same hospital as the Stanford images, so that score is optimistic.',
        ],
        'exp9_blood' => [
            'title' => 'Learns to decline blood',
            'images' => 730000,
            'about' => 'Even sources, plus 70,000 blood images taught as none of the nine tissues.',
            'caution' => 'The added images come from the same hospital as the Stanford images, so that score is optimistic. '
                . 'Blood is learned and measured at the same hospital too.',
        ],
        'exp9_blood_no_fct' => [
            'title' => 'Learns to decline blood',
            'images' => 660000,
            'about' => 'Even sources with one stroma source, plus 70,000 blood images taught as none of the nine tissues.',
            'caution' => 'The added images come from the same hospital as the Stanford images, so that score is optimistic. '
                . 'Blood is learned and measured at the same hospital too.',
        ],
        'exp10_final_candidate' => [
            'title' => 'Blood and wider context',
            'images' => 730000,
            'about' => 'Learns to decline blood, with one more layer.',
            'caution' => 'The added images come from the same hospital as the Stanford images, so that score is optimistic. '
                . 'Blood is learned and measured at the same hospital too.',
        ],
        'exp10_final_candidate_no_fct' => [
            'title' => 'Blood and wider context',
            'images' => 660000,
            'about' => 'Learns to decline blood with one stroma source, and one more layer.',
            'caution' => 'The added images come from the same hospital as the Stanford images, so that score is optimistic. '
                . 'Blood is learned and measured at the same hospital too.',
        ],
    ],
];
