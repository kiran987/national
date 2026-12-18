// Winter 2027 class timetable. One entry per class; the schedule page groups them by weekday.
// To change a time, date, price or status, edit it here. Nothing else on the schedule page needs touching.

export type Weekday = 'Tuesday' | 'Wednesday' | 'Thursday' | 'Friday';
export type Sport = 'Badminton' | 'Volleyball';
export type Status = 'Open' | 'Full';

export interface Venue {
  id: string;
  name: string;
  short: string;
  address: string;
  mapUrl: string;
}

export interface ScheduleSession {
  id: string;
  sport: Sport;
  name: string;
  batch?: string;
  ages: string;
  venueId: string;
  days: Weekday[];
  start: string; // 24h "HH:MM"
  end: string;
  dates: string[]; // ISO dates, every session (all weekdays)
  status: Status;
  price?: string;
  note?: string;
  closes?: string;
  registerUrl?: string;
  detailsUrl?: string;
}

export const venues: Record<string, Venue> = {
  uofr: {
    id: 'uofr',
    name: 'Green Gym, University of Regina',
    short: 'U of R Green Gym',
    address: '3737 Wascana Parkway, Regina, SK S4S 0A2',
    mapUrl: 'https://www.google.com/maps/search/?api=1&query=University+of+Regina+Green+Gym+3737+Wascana+Parkway+Regina',
  },
  eastview: {
    id: 'eastview',
    name: 'Eastview Community Centre',
    short: 'Eastview',
    address: '615 6th Avenue, Regina, SK',
    mapUrl: 'https://www.google.com/maps/search/?api=1&query=Eastview+Community+Centre+615+6th+Avenue+Regina',
  },
};

const BADMINTON_URL = 'https://app.teamlinkt.com/register/find/nationalathleticsacademy?cid=81569';
const VOLLEYBALL_URL = 'https://app.teamlinkt.com/register/find/nationalathleticsacademy?cid=81602';

// Tuesdays and Thursdays at the University, Jan 26 to Mar 11. No sessions Feb 9 to 18.
const UOFR_DATES = [
  '2027-01-26', '2027-01-28', '2027-02-02', '2027-02-04', '2027-02-23',
  '2027-02-25', '2027-03-02', '2027-03-04', '2027-03-09', '2027-03-11',
];
// Fridays at Eastview, Jan 15 to Mar 19.
const EASTVIEW_DATES = [
  '2027-01-15', '2027-01-22', '2027-01-29', '2027-02-05', '2027-02-12',
  '2027-02-19', '2027-02-26', '2027-03-05', '2027-03-12', '2027-03-19',
];

export const sessions: ScheduleSession[] = [
  // Badminton, University of Regina Green Gym
  { id: 'smash-juniors-1', sport: 'Badminton', name: 'Smash Juniors', batch: 'Batch 1', ages: 'Ages 6–10', venueId: 'uofr', days: ['Tuesday', 'Thursday'], start: '18:00', end: '18:45', dates: UOFR_DATES, status: 'Open', price: '$150', note: 'Open, mixed-level class.', registerUrl: BADMINTON_URL },
  { id: 'smash-elite-1', sport: 'Badminton', name: 'Smash Elite', batch: 'Batch 1', ages: 'Ages 11–16', venueId: 'uofr', days: ['Tuesday', 'Thursday'], start: '18:00', end: '18:45', dates: UOFR_DATES, status: 'Open', price: '$175', note: 'Open, mixed-level class.', registerUrl: BADMINTON_URL },
  { id: 'smash-pro', sport: 'Badminton', name: 'Smash Pro', ages: 'Ages 10–16', venueId: 'uofr', days: ['Tuesday', 'Thursday'], start: '18:00', end: '19:30', dates: UOFR_DATES, status: 'Open', price: '$295', note: 'Intensive tactical training and matchplay.', registerUrl: BADMINTON_URL },
  { id: 'smash-juniors-2', sport: 'Badminton', name: 'Smash Juniors', batch: 'Batch 2', ages: 'Ages 6–10', venueId: 'uofr', days: ['Tuesday', 'Thursday'], start: '18:45', end: '19:30', dates: UOFR_DATES, status: 'Open', price: '$150', note: 'Open, mixed-level class.', registerUrl: BADMINTON_URL },
  { id: 'smash-elite-2', sport: 'Badminton', name: 'Smash Elite', batch: 'Batch 2', ages: 'Ages 11–16', venueId: 'uofr', days: ['Tuesday', 'Thursday'], start: '18:45', end: '19:30', dates: UOFR_DATES, status: 'Open', price: '$175', note: 'Open, mixed-level class.', registerUrl: BADMINTON_URL },

  // Volleyball, Eastview Community Centre
  { id: 'spike-juniors-eastview', sport: 'Volleyball', name: 'Spike Juniors', ages: 'Ages 10–12', venueId: 'eastview', days: ['Friday'], start: '18:00', end: '19:00', dates: EASTVIEW_DATES, status: 'Open', price: '$200', closes: 'Registration closes Jan 11, 11:55 PM', registerUrl: VOLLEYBALL_URL },
  { id: 'spike-elite-eastview', sport: 'Volleyball', name: 'Spike Elite', ages: 'Ages 13–15', venueId: 'eastview', days: ['Friday'], start: '19:00', end: '20:00', dates: EASTVIEW_DATES, status: 'Open', price: '$230', closes: 'Registration closes Jan 11, 11:55 PM', registerUrl: VOLLEYBALL_URL },

  // Volleyball, University of Regina Green Gym (full)
  { id: 'spike-juniors-uofr', sport: 'Volleyball', name: 'Spike Juniors', ages: 'Ages 8–12', venueId: 'uofr', days: ['Tuesday', 'Thursday'], start: '18:00', end: '19:15', dates: UOFR_DATES, status: 'Full', detailsUrl: '/programs/archive/volleyball-winter-2027-university/' },
  { id: 'spike-elite-uofr', sport: 'Volleyball', name: 'Spike Elite', ages: 'Ages 13–16', venueId: 'uofr', days: ['Tuesday', 'Thursday'], start: '18:00', end: '19:30', dates: UOFR_DATES, status: 'Full', detailsUrl: '/programs/archive/volleyball-winter-2027-university/' },
];

export const noSessionsNote = 'No sessions at the U of R Green Gym from February 9 to 18.';
