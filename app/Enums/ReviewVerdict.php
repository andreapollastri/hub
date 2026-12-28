<?php

namespace App\Enums;

enum ReviewVerdict: string
{
    case Approved = 'approved';
    case Changes = 'changes';
    case Comment = 'comment';
}
