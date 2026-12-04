<?php

namespace App\Modules\Messaging;

final class ConversationTopics
{
    private const CATEGORIES = [
        'getting-to-know-you' => ['Getting to know you', [
            'What small thing can instantly improve your day?',
            'What is something people often get wrong about you?',
            'What is a tradition you hope to keep?',
        ]],
        'fun' => ['Fun', [
            'What would your friends nominate you for in a funny awards show?',
            'If you opened a pop-up shop for a day, what would it sell?',
            'What tiny inconvenience would you ban forever?',
        ]],
        'relationships' => ['Relationships', [
            'What makes you feel listened to?',
            'What does consistency look like to you?',
            'What is a small gesture that means a lot to you?',
        ]],
        'ambitions' => ['Ambitions', [
            'What skill would you learn if you had one free afternoon every week?',
            'What is one goal you are quietly working on?',
            'What kind of work would you like to be remembered for?',
        ]],
        'deep-conversations' => ['Deep conversations', [
            'What opinion have you changed your mind about recently?',
            'What has taught you the most about being patient?',
            'What does a good life look like on an ordinary Tuesday?',
        ]],
        'student-life' => ['Student life', [
            'What is the best advice you would give a new student?',
            'What is one thing school never taught you that you use all the time?',
            'When you have a busy week, what keeps you grounded?',
        ]],
        'lifestyle' => ['Lifestyle', [
            'What is your ideal low-budget weekend?',
            'What meal feels like home to you?',
            'Which place in Nigeria would you like to explore next?',
        ]],
    ];

    public function categories(): array
    {
        $categories = [];
        foreach (self::CATEGORIES as $slug => [$label, $questions]) {
            $topics = [];
            foreach ($questions as $index => $question) {
                $topics[] = ['id' => $slug.'-'.($index + 1), 'question' => $question];
            }
            $categories[] = ['id' => $slug, 'label' => $label, 'topics' => $topics];
        }

        return $categories;
    }

    public function question(string $id): string
    {
        foreach ($this->categories() as $category) {
            foreach ($category['topics'] as $topic) {
                if ($topic['id'] === $id) {
                    return $topic['question'];
                }
            }
        }

        abort(404);
    }
}
