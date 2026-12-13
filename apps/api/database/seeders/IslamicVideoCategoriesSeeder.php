<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Genres\Models\Genres;

final class IslamicVideoCategoriesSeeder extends Seeder
{
    /** @var array<string, array{name: string, name_bn: string, description: string}> */
    private const CATEGORIES = [
        'quran-recitation-memorization' => ['name' => 'Qur’an Recitation & Memorization', 'name_bn' => 'কুরআন তিলাওয়াত ও হিফজ', 'description' => 'Qur’an recitation, tajwid, memorization, and revision.'],
        'tafsir-quranic-studies' => ['name' => 'Tafsir & Qur’anic Studies', 'name_bn' => 'তাফসির ও কুরআন শিক্ষা', 'description' => 'Tafsir and study of Qur’anic themes and teachings.'],
        'hadith-sunnah' => ['name' => 'Hadith & Sunnah', 'name_bn' => 'হাদিস ও সুন্নাহ', 'description' => 'Hadith lessons and guidance from the Sunnah.'],
        'seerah-prophetic-stories' => ['name' => 'Seerah & Stories of the Prophets', 'name_bn' => 'সীরাত ও নবীদের কাহিনি', 'description' => 'The life of Prophet Muhammad and accounts of the prophets.'],
        'aqidah-islamic-beliefs' => ['name' => 'Aqidah & Islamic Beliefs', 'name_bn' => 'আকিদা ও ইসলামী বিশ্বাস', 'description' => 'Islamic creed, beliefs, and foundational concepts.'],
        'fiqh-daily-worship' => ['name' => 'Fiqh & Daily Worship', 'name_bn' => 'ফিকহ ও দৈনন্দিন ইবাদত', 'description' => 'Practical fiqh and guidance for worship and daily life.'],
        'waz-bayan-islamic-lectures' => ['name' => 'Waz, Bayan & Islamic Lectures', 'name_bn' => 'ওয়াজ, বয়ান ও ইসলামী আলোচনা', 'description' => 'Islamic talks, lessons, and public lectures.'],
        'khutbah-friday-sermons' => ['name' => 'Khutbah & Friday Sermons', 'name_bn' => 'খুতবা ও জুমার বয়ান', 'description' => 'Friday khutbahs and other sermon recordings.'],
        'dua-dhikr-ruqyah' => ['name' => 'Du’a, Dhikr & Ruqyah', 'name_bn' => 'দোয়া, জিকির ও রুকইয়াহ', 'description' => 'Supplications, remembrance, and ruqyah education.'],
        'islamic-history-civilization' => ['name' => 'Islamic History & Civilization', 'name_bn' => 'ইসলামের ইতিহাস ও সভ্যতা', 'description' => 'Islamic history, scholarship, and civilization.'],
        'family-parenting-youth' => ['name' => 'Family, Parenting & Youth', 'name_bn' => 'পরিবার, সন্তান প্রতিপালন ও যুবসমাজ', 'description' => 'Faith-informed family life, parenting, and youth topics.'],
        'children-islamic-learning' => ['name' => 'Children’s Islamic Learning', 'name_bn' => 'শিশুদের ইসলামী শিক্ষা', 'description' => 'Age-appropriate Islamic learning for children.'],
        'hajj-umrah' => ['name' => 'Hajj & Umrah', 'name_bn' => 'হজ ও উমরাহ', 'description' => 'Guidance, preparation, and learning about Hajj and Umrah.'],
        'islamic-lifestyle-personal-development' => ['name' => 'Islamic Lifestyle & Personal Development', 'name_bn' => 'ইসলামী জীবনধারা ও আত্মোন্নয়ন', 'description' => 'Ethics, character, wellbeing, and personal growth.'],
    ];

    public function run(): void
    {
        foreach (self::CATEGORIES as $slug => $category) {
            if (Genres::query()->where('slug', $slug)->exists()) {
                continue;
            }

            Genres::query()->create($category + ['slug' => $slug, 'status' => true]);
        }
    }
}
