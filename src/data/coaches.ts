export interface Director {
  name: string;
  role: string;
}

export interface LeadershipMember {
  name: string;
  role: string;
}

export interface Coach {
  id: string;
  name: string;
  role: string;
  sports: string[];
  certifications: string[];
  bio: string;
  emoji: string;
  photo?: string;
  portrait?: string;
}

export const directors: Director[] = [
  {
    name: 'Lijas Hamza',
    role: 'Director',
  },
  {
    name: 'Akash Pillai',
    role: 'Director',
  },
];

export const leadership: LeadershipMember[] = [
  {
    name: 'Kiran Nair Raveendran',
    role: 'Director of Operations',
  },
  {
    name: 'Shyam Krishnan (SK)',
    role: 'Technical Director & Martial Arts Trainer',
  },
];

export const coaches: Coach[] = [
  {
    id: 'kyran-zimmerman',
    name: 'Kyran J. Zimmerman',
    role: 'Head Coach – Basketball & Volleyball',
    sports: ['Basketball', 'Volleyball', 'Tournaments'],
    certifications: ['NCCP Registered (EAP)', 'Respect in Sport (Activity Leader)', 'RPS CRC-VSS Screened'],
    bio: 'Kyran J. Zimmerman is a passionate basketball and volleyball coach with experience as both a competitive athlete and coach. He played both sports throughout high school and continued his volleyball career at the club level, playing with RVC from 2021–2023 and Golden Ticket from 2023–2024.\n\nKyran began his coaching journey as an Assistant Basketball Coach with YAS Basketball Academy in 2019 and has spent the past two years working as a Sport Instructor with the City of Regina at the Sportsplex, gaining valuable experience working with athletes of different ages and skill levels.\n\nAs a fitness enthusiast, Kyran is passionate about helping athletes develop their skills, improve their confidence, and reach their individual goals. His coaching approach focuses on creating a positive, energetic, and supportive environment where athletes can learn, stay active, and enjoy the game.',
    emoji: '🏀',
    photo: '/images/team/kyran-zimmerman.webp',
    portrait: '/images/team/kyran-zimmerman-portrait.webp',
  },
  {
    id: 'pruthviraj-desai',
    name: 'Pruthviraj Desai',
    role: 'Badminton Coach',
    sports: ['Badminton'],
    certifications: [
      'NCCP Making Head Way in Sport',
      'NCCP Emergency Action Plan',
      'Safe Sport Training (Decision Makers, Direct & No Direct Athlete Contact)',
      'Understanding the Rule of Two',
      'Coaching in Canada',
      'Canada Games Coaching',
      'Mental Health in Sport',
      'Anti-racism in Coaching',
      'Gender-based Violence in Sport',
      'Bystander Empowerment',
      'Asthma Management in Sports',
    ],
    bio: 'Pruthviraj Desai is a national-level badminton player from India who has moved from top-level competition into coaching. He represented The Maharaja Sayajirao University of Baroda at the All India Inter-University Badminton Championships for three consecutive years and earned top provincial seeding during his playing career.\n\nHe trained and received personal coaching from international-level coaches, which gave him a deep understanding of technical fundamentals, footwork, match strategy, tactical awareness and competitive performance.\n\nPruthviraj has coached players of every level and age, from children aged 6 to under-17 through to adult and veteran players aged 40 and over. His approach combines technical development, physical conditioning, discipline, confidence and sportsmanship, built on a strong foundation in the game.\n\nHe is committed to an inclusive, well-structured learning environment where every player can build their skills, grow in confidence and work towards their own badminton goals.',
    emoji: '🏸',
    photo: '/images/team/pruthviraj-desai.webp',
    portrait: '/images/team/pruthviraj-desai-portrait.webp',
  },
];
