// بيانات تجريبية لصفحات "اجتماعيات" (تعازي، تهاني، شهداء المهنة).
// لا يوجد API لها بعد؛ استبدل هذه القوائم باستدعاء الـAPI عند توفره.

export interface CondolenceItem {
  id: number
  title: string
  excerpt: string
  date: string
}

export interface CongratulationItem {
  id: number
  category: 'national' | 'religious' | 'special'
  title: string
  excerpt: string
  date: string
}

export interface MartyrItem {
  id: number
  // شهيد أو فقيد (وفاة طبيعية)
  kind: 'martyr' | 'deceased'
  name: string
  title: string
  location: string
  date: string
  // رابط الصورة الشخصية؛ بدونها بتظهر صورة بديلة
  photo?: string
  // كلمة الاتحاد في الوداع
  tribute: string
}

export const condolences: CondolenceItem[] = [
  { id: 1, title: 'في وفاة المهندس أحمد محمد علي', excerpt: 'يتقدم اتحاد المقاولين بخالص العزاء والمواساة إلى أسرة الفقيد وذويه، سائلين الله أن يتغمده بواسع رحمته.', date: '2026-10-14' },
  { id: 2, title: 'في وفاة الموظفة سارة خالد أحمد', excerpt: 'بقلوب مؤمنة بقضاء الله وقدره ننعى إلى الزملاء والأهل الكرام فقيدتنا، رحمها الله وأسكنها فسيح جناته.', date: '2026-10-10' },
  { id: 3, title: 'في وفاة المهندس يوسف علي حسن', excerpt: 'نتقدم بأحر التعازي إلى عائلة الفقيد ورفاق دربه في قطاع المقاولات، وإنا لله وإنا إليه راجعون.', date: '2026-10-05' },
  { id: 4, title: 'في وفاة الحاج محمود سليمان الأغا', excerpt: 'ينعى الاتحاد أحد رواد العمل الإنشائي وأصحاب البصمة الطيبة، ويسأل الله له المغفرة والرضوان.', date: '2026-09-28' },
]

export const congratulationCategories = [
  { key: 'all', label: 'كل التبريكات' },
  { key: 'national', label: 'مناسبات وطنية' },
  { key: 'religious', label: 'مناسبات دينية' },
  { key: 'special', label: 'مناسبات خاصة' },
] as const

export const congratulations: CongratulationItem[] = [
  { id: 1, category: 'national', title: 'تهنئة بمناسبة ذكرى يوم الأرض', excerpt: 'كل عام وأرضنا بخير، وكل عام ونحن أكثر تمسكاً بها وإعماراً لها.', date: '2026-03-30' },
  { id: 2, category: 'special', title: 'تهنئة بالنجاح والتفوق', excerpt: 'نبارك لأبناء أعضاء الاتحاد تفوقهم ونجاحهم، ومستقبل مشرق بإبداعكم وتميزكم.', date: '2026-07-28' },
  { id: 3, category: 'religious', title: 'تهنئة بمناسبة شهر رمضان المبارك', excerpt: 'تقبل الله منا ومنكم صالح الأعمال، وكل عام وأنتم بخير.', date: '2026-02-18' },
  { id: 4, category: 'religious', title: 'تهنئة بمناسبة عيد الأضحى المبارك', excerpt: 'كل عام وأنتم بخير، أعاده الله علينا وعليكم باليمن والبركات.', date: '2026-05-27' },
  { id: 5, category: 'special', title: 'تهنئة بالمولود الجديد', excerpt: 'نبارك لزميلنا قدوم مولوده الجديد، جعله الله قرة عين لوالديه وبارك لهما فيه.', date: '2026-08-12' },
]

const martyrTribute = (name: string) =>
  `ينعى اتحاد المقاولين الفلسطينيين الزميل ${name}، الذي ارتقى شهيداً وهو على رأس عمله في ميدان البناء والإعمار. `
  + 'كان مثالاً في الإخلاص والتفاني، وترك بصمة طيبة في كل مشروع شارك فيه. نسأل الله أن يتقبّله في الشهداء، '
  + 'وأن يلهم أهله وذويه وزملاءه جميل الصبر وحسن العزاء.'

const deceasedTribute = (name: string) =>
  `بقلوب مؤمنة بقضاء الله وقدره، ينعى اتحاد المقاولين الفلسطينيين الزميل ${name}، أحد أعضاء الاتحاد الأوفياء `
  + 'الذين أفنوا أعمارهم في خدمة قطاع المقاولات. نسأل الله أن يتغمّده بواسع رحمته ويسكنه فسيح جناته، '
  + 'وإنا لله وإنا إليه راجعون.'

const entry = (id: number, kind: MartyrItem['kind'], name: string, title: string, location: string, date: string): MartyrItem =>
  ({ id, kind, name, title, location, date, tribute: kind === 'martyr' ? martyrTribute(name) : deceasedTribute(name) })

export const martyrs: MartyrItem[] = [
  entry(1, 'martyr', 'م. أحمد محمد علي', 'مهندس موقع . عضو الاتحاد', 'غزة', '2025-08-12'),
  entry(2, 'martyr', 'م. خالد سامي النجار', 'مهندس مدني . عضو الاتحاد', 'خانيونس', '2025-08-05'),
  entry(3, 'deceased', 'الحاج محمود سليمان الأغا', 'مقاول . عضو الاتحاد', 'خانيونس', '2025-07-28'),
  entry(4, 'martyr', 'محمود إبراهيم شعث', 'مقاول إنشاءات . عضو الاتحاد', 'رفح', '2025-07-19'),
  entry(5, 'martyr', 'م. يوسف عمر الحلو', 'مشرف مشاريع . عضو الاتحاد', 'غزة', '2025-07-02'),
  entry(6, 'deceased', 'سالم عبد الله أبو شمالة', 'مقاول . عضو الاتحاد', 'دير البلح', '2025-06-21'),
  entry(7, 'martyr', 'رائد سالم أبو عودة', 'مقاول طرق . عضو الاتحاد', 'جباليا', '2025-06-14'),
  entry(8, 'martyr', 'م. سعيد ماهر القيشاوي', 'مهندس معماري . عضو الاتحاد', 'غزة', '2025-05-30'),
  entry(9, 'deceased', 'م. فؤاد حسن الشوا', 'مقاول . عضو الاتحاد', 'غزة', '2025-05-11'),
  entry(10, 'martyr', 'عماد خليل أبو ريدة', 'مقاول بنية تحتية . عضو الاتحاد', 'خانيونس', '2025-04-26'),
  entry(11, 'martyr', 'م. باسل ناصر حمدان', 'مهندس كهرباء . عضو الاتحاد', 'النصيرات', '2025-04-03'),
  entry(12, 'deceased', 'الحاج عبد الرحمن الفرا', 'مقاول . عضو الاتحاد', 'خانيونس', '2025-03-17'),
]

export function formatSocialDate(d: string): string {
  const [y, m, day] = d.split('-')
  return `${y} / ${m} / ${day}`
}

const AR_MONTHS = ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر']

// "2025-08-12" ← "12 أغسطس 2025"
export function formatSocialDateLong(d: string): string {
  const [y, mo, day] = d.split('-')
  return `${Number(day)} ${AR_MONTHS[Number(mo) - 1]} ${y}`
}
