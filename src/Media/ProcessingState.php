<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Media;

enum ProcessingState: string
{
    case Pending = 'pending';
    case InProgress = 'in_progress';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
}
