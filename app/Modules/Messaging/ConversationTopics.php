<?php

namespace App\Modules\Messaging;

final class ConversationTopics
{
    private const CATEGORIES = [
        'getting-to-know-you' => ['Getting to know you', [
            'What small thing can instantly improve your day?',
            'What is something people often get wrong about you?',
            'What is a tradition you hope to keep?',
            'What could you happily talk about for an hour?',
            'Which small decision changed your life more than expected?',
            'What is a habit your friends immediately associate with you?',
            'What is one thing that always makes you curious?',
            'What would be in a starter pack for getting to know you?',
            'What is something you enjoy much more than people expect?',
        ]],
        'fun' => ['Fun', [
            'What would your friends nominate you for in a funny awards show?',
            'If you opened a pop-up shop for a day, what would it sell?',
            'What tiny inconvenience would you ban forever?',
            'What food would make the funniest national mascot?',
            'Which normal errand would make the best reality show?',
            'If your week was a film, who would narrate it?',
            'What would your imaginary band be called?',
            'Which boring task would you turn into a competitive sport?',
            'What is the weirdest teamwork challenge you can invent?',
        ]],
        'relationships' => ['Relationships', [
            'What makes you feel listened to?',
            'What does consistency look like to you?',
            'What is a small gesture that means a lot to you?',
            'What makes a first conversation feel easy for you?',
            'How do you know when a friendship is becoming a close one?',
            'What is your favourite way to spend time with someone?',
            'What does a good apology sound like to you?',
            'What do you notice when someone really makes an effort?',
            'How would you plan a memorable date on a tiny budget?',
        ]],
        'ambitions' => ['Ambitions', [
            'What skill would you learn if you had one free afternoon every week?',
            'What is one goal you are quietly working on?',
            'What kind of work would you like to be remembered for?',
            'What would you try if you had a month to experiment?',
            'What small win would make this week feel successful?',
            'Who inspires you to make things happen?',
            'What is a dream project you would do with a friend?',
            'Which challenge would your future self thank you for taking on?',
            'What would you love to be confidently bad at before getting good?',
        ]],
        'deep-conversations' => ['Deep conversations', [
            'What opinion have you changed your mind about recently?',
            'What has taught you the most about being patient?',
            'What does a good life look like on an ordinary Tuesday?',
            'What does growing up mean to you now?',
            'What value do you want to protect when life gets busy?',
            'What is a quiet act of kindness you noticed recently?',
            'How has your definition of success changed?',
            'What do you wish more people felt comfortable saying out loud?',
            'What do you want people to feel after spending time with you?',
        ]],
        'student-life' => ['Student life', [
            'What is the best advice you would give a new student?',
            'What is one thing school never taught you that you use all the time?',
            'When you have a busy week, what keeps you grounded?',
            'What is your best campus food tip?',
            'What would your dream elective be called?',
            'What keeps a group project from turning into chaos?',
            'What is the funniest thing that happened during a lecture or training?',
            'Which study ritual actually works for you?',
            'What is one upgrade you would make to a student common room?',
        ]],
        'lifestyle' => ['Lifestyle', [
            'What is your ideal low-budget weekend?',
            'What meal feels like home to you?',
            'Which place in Nigeria would you like to explore next?',
            'Where do you take someone who is visiting your city for the first time?',
            'What dish would you teach a friend to make?',
            'What song makes walking feel like a film scene?',
            'What is your ideal rainy-day routine?',
            'Which Nigerian city would you choose for a food tour?',
            'What is one thing you would always pack for a road trip?',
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
