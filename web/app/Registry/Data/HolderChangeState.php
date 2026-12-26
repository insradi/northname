<?php

namespace App\Registry\Data;

/**
 * What a registry answers when asked to make somebody else the holder (P66).
 */
enum HolderChangeState: string
{
    case Done = 'done';

    /** Nothing has changed yet: the registry has emailed the holder it has a key, and makes the change only with it. */
    case KeySent = 'key_sent';
}
