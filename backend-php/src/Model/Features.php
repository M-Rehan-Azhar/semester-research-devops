<?php

declare(strict_types=1);

namespace App\Model;

/** Feature lists shared by validation, feature engineering and the planner. */
final class Features
{
    public const INPUT = [
        'platform', 'hour_of_day', 'day_of_week',
        'followers', 'account_age_days', 'verified',
        'topic', 'language', 'content_length', 'media_type', 'num_hashtags',
        'sentiment_category', 'sentiment_positive', 'sentiment_negative', 'sentiment_neutral',
        'toxicity_score', 'location',
    ];
    public const DERIVED = ['is_weekend', 'follower_growth_rate'];
    public const MODEL = [...self::INPUT, ...self::DERIVED];
    public const CATEGORICAL = ['platform', 'day_of_week', 'topic', 'language',
        'media_type', 'sentiment_category', 'location'];
    public const SENTIMENT = ['sentiment_positive', 'sentiment_negative', 'sentiment_neutral'];

    /** Levers an author controls at posting time (posting planner). */
    public const CONTROLLABLE = [
        'hour_of_day' => [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23],
        'day_of_week' => ['0', '1', '2', '3', '4', '5', '6'],
        'media_type' => ['Image', 'Link', 'Poll', 'Text', 'Video'],
        'num_hashtags' => [0, 1, 2, 3, 5, 7, 10],
    ];

    public const FRIENDLY = [
        'platform' => 'Platform', 'hour_of_day' => 'Posting hour', 'day_of_week' => 'Day of week',
        'is_weekend' => 'Weekend', 'followers' => 'Followers', 'account_age_days' => 'Account age',
        'verified' => 'Verified account', 'topic' => 'Topic', 'language' => 'Language',
        'content_length' => 'Content length', 'media_type' => 'Media type',
        'num_hashtags' => 'Hashtags', 'sentiment_category' => 'Sentiment',
        'sentiment_positive' => 'Positive tone', 'sentiment_negative' => 'Negative tone',
        'sentiment_neutral' => 'Neutral tone', 'toxicity_score' => 'Toxicity',
        'location' => 'Region', 'follower_growth_rate' => 'Follower growth rate',
    ];

    public const DAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

    /** 0 = Mon ... 6 = Sun (day_of_week arrives as the category "0".."6"). */
    public static function dayName(mixed $day): string
    {
        if (!is_numeric($day)) {
            throw new \InvalidArgumentException('Invalid day_of_week');
        }
        return self::DAYS[(int) $day] ?? throw new \InvalidArgumentException('Invalid day_of_week');
    }

    public static function isCategorical(string $name): bool
    {
        return in_array($name, self::CATEGORICAL, true);
    }
}
