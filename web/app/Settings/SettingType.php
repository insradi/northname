<?php

namespace App\Settings;

enum SettingType: string
{
    case Text = 'text';
    case Textarea = 'textarea';
    case Email = 'email';
    case Url = 'url';
    case Integer = 'integer';
    case Boolean = 'boolean';
    case Select = 'select';

    /** Several of the options, or none: stored as their keys with commas between them, or "none". */
    case Choices = 'choices';

    /** Write-only: never shown again after saving. */
    case Secret = 'secret';

    /** Write-only and never stored on server: forwarded to node (P24). */
    case NodeSecret = 'node_secret';
}
