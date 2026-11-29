<?php

namespace App\Enums;

/**
 * What a Radar watches: a creator (target = influencer id), a keyword, or a topic (target = topic id).
 */
enum RadarType: string
{
    case Creator = 'creator';
    case Keyword = 'keyword';
    case Topic = 'topic';
}
