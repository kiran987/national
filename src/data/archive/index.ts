import type { DetailedProgram } from '../programs';
import { badmintonFall2026, badmintonFall2026Schedule } from './badminton-fall-2026';
import { volleyballFall2026, volleyballFall2026Schedule } from './volleyball-fall-2026';
import { volleyballWinter2027University, volleyballWinter2027UniversitySchedule } from './volleyball-winter-2027-university';

export interface ArchivedProgram {
  slug: string;
  sport: string;
  season: string;
  dates: string;
  archivedOn: string;
  program: DetailedProgram;
  schedule: Record<string, any>[];
  currentUrl: string;
  currentLabel: string;
  /** Replaces the default "Registration is closed" text. */
  intro?: string;
  /** Replaces the "Archived · season" chip. */
  chip?: string;
  /** Replaces the bold "This program has been archived." lead. */
  noticeTitle?: string;
}

// To archive a program: snapshot its DetailedProgram into src/data/archive/<name>.ts,
// add an entry here, and it appears automatically under /programs/archive/.
export const archivedPrograms: ArchivedProgram[] = [
  {
    slug: 'badminton-fall-2026',
    sport: 'Badminton',
    season: 'Fall 2026',
    dates: 'Oct 22 – Dec 10, 2026',
    archivedOn: 'November 2026',
    program: badmintonFall2026,
    schedule: badmintonFall2026Schedule as Record<string, any>[],
    currentUrl: '/programs/badminton/',
    currentLabel: 'See the current badminton program',
  },
  {
    slug: 'volleyball-fall-2026',
    sport: 'Volleyball',
    season: 'Fall 2026',
    dates: 'Oct 22 – Dec 10, 2026',
    archivedOn: 'November 2026',
    program: volleyballFall2026,
    schedule: volleyballFall2026Schedule as Record<string, any>[],
    currentUrl: '/programs/volleyball/',
    currentLabel: 'See the current volleyball program',
  },
  {
    slug: 'volleyball-winter-2027-university',
    sport: 'Volleyball',
    season: 'Winter 2027 · University of Regina',
    dates: 'Jan 26 – Mar 11, 2027',
    archivedOn: 'December 2026',
    program: volleyballWinter2027University,
    schedule: volleyballWinter2027UniversitySchedule as Record<string, any>[],
    currentUrl: '/programs/volleyball/',
    currentLabel: 'See the Eastview volleyball program',
    chip: 'University of Regina session · Full',
    noticeTitle: 'This session is full.',
    intro: 'It is no longer taking registrations. Families registered in the University of Regina Tuesday and Thursday session can find its details below. Registration is still open for Fridays at Eastview Community Centre.',
  },
];
