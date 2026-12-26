<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Enums;

enum ResourceType: string
{
    case Text = 'text';
    case Sheet = 'sheet';
    case Pdf = 'pdf';
    case Html = 'html';
    case Slides = 'slides';
    case Board = 'board';
    case Mail = 'mail';
    case Cloud = 'cloud';
}
