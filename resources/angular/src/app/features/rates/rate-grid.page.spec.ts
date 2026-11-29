import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';

import { RateGrid, RateGridDay } from '../../core/bff/types';
import { addDays } from '../inventory/inventory.page';
import { RateGridPage } from './rate-grid.page';

const std = { id: 'std', name: 'Standard', code: 'STD', base_occupancy: 2, max_adults: 2, max_children: 1, max_occupancy: 3, is_active: true };
const dlx = { id: 'dlx', name: 'Deluxe', code: 'DLX', base_occupancy: 2, max_adults: 3, max_children: 2, max_occupancy: 4, is_active: true };

function day(date: string, price: number, extra: Partial<RateGridDay> = {}): RateGridDay {
  return {
    date, price_minor: price, is_override: false, available: 5, closed: false, closed_to_arrival: false, closed_to_departure: false,
    min_stay: null, max_stay: null, min_advance_days: null, max_advance_days: null, ...extra,
  };
}

function grid(from: string, version = '"v1"'): RateGrid {
  const dates = Array.from({ length: 14 }, (_, i) => addDays(from, i));
  return {
    rate_plan: { id: 'bar', name: 'Best Available Rate', code: 'BAR', is_active: true },
    currency: 'NGN', from, to: dates[13], first_date: '2026-12-01', last_date: '2028-11-30',
    min_price_minor: null, max_price_minor: null, dates,
    rows: [
      { room_type: std, base_price_minor: 4500000, days: dates.map((d, i) => day(d, i === 3 ? 5500000 : 4500000, i === 3 ? { is_override: true, min_stay: 2, closed_to_arrival: true } : {})) },
      { room_type: dlx, base_price_minor: 6500000, days: dates.map((d, i) => day(d, 6500000, i === 5 ? { closed: true } : {})) },
    ],
    version,
  };
}

const meta = { rate_plans: [{ id: 'bar', name: 'Best Available Rate', code: 'BAR', is_active: true }, { id: 'nrf', name: 'Saver', code: 'NRF', is_active: true }] };

describe('RateGridPage', () => {
  let fixture: ComponentFixture<RateGridPage>;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({ providers: [provideHttpClient(), provideHttpClientTesting(), provideRouter([])] });
    http = TestBed.inject(HttpTestingController);
    fixture = TestBed.createComponent(RateGridPage);
    fixture.detectChanges();
    http.expectOne((req) => req.url === '/bff/rates/grid').flush({ data: grid('2026-11-20'), meta });
    http.expectOne((req) => req.url === '/bff/rates/grid' && req.params.get('from') === '2026-12-01').flush({ data: grid('2026-12-01'), meta });
    fixture.detectChanges();
  });

  afterEach(() => http.verify());

  const element = () => fixture.nativeElement as HTMLElement;
  const page = () => fixture.componentInstance as unknown as {
    bulkForm: RateGridPage['bulkForm'];
    copyForm: RateGridPage['copyForm'];
    selectCell(row: number, col: number, extend: boolean): void;
    applyBulk(): void;
    applyCopy(): void;
    toggleWeekday(day: number, checked: boolean): void;
  };

  it('shows prices, overrides, restriction badges and units left', () => {
    const text = element().textContent ?? '';
    expect(text).toContain('45,000');
    expect(text).toContain('55,000');
    expect(text).toContain('CTA');
    expect(text).toContain('≥2n');
    expect(text).toContain('Closed');
    expect(text).toContain('5 left');
  });

  it('selecting a rectangle fills the room types and dates', () => {
    page().selectCell(0, 2, false);
    page().selectCell(1, 4, true);
    fixture.detectChanges();

    expect(page().bulkForm.controls.from.value).toBe('2026-12-03');
    expect(page().bulkForm.controls.to.value).toBe('2026-12-05');
    expect(page().copyForm.controls.source_to.value).toBe('2026-12-05');
    expect(element().querySelectorAll('table button[aria-pressed="true"]').length).toBe(6);
  });

  it('sends only the chosen changes, in minor units, with If-Match', () => {
    page().selectCell(0, 0, false);
    page().selectCell(0, 6, true);
    page().bulkForm.patchValue({ price: 'set', price_value: 52000.5, min_stay: 'set', min_stay_value: 2, closed: 'no', reason: ' Weekend ' });
    [1, 2, 3, 4, 7].forEach((d) => page().toggleWeekday(d, false));
    page().applyBulk();

    const request = http.expectOne('/bff/rates/grid');
    expect(request.request.method).toBe('PUT');
    expect(request.request.headers.get('If-Match')).toBe('"v1"');
    expect(request.request.body).toEqual({
      rate_plan_id: 'bar', room_type_ids: ['std'], from: '2026-12-01', to: '2026-12-07', weekdays: [5, 6],
      changes: { price_minor: 5200050, closed: false, min_stay: 2 }, reason: 'Weekend',
    });

    request.flush({ data: { cells_changed: 2, version: '"v2"' } });
    http.expectOne((req) => req.url === '/bff/rates/grid').flush({ data: grid('2026-12-01', '"v2"'), meta });
    fixture.detectChanges();
    expect(element().textContent).toContain('Rates updated on 2 room-type nights.');
  });

  it('reloads and explains when someone else changed the rates (412)', () => {
    page().bulkForm.patchValue({ price: 'clear' });
    page().applyBulk();

    http.expectOne('/bff/rates/grid').flush(
      { type: 'about:blank', title: 'Rates changed', status: 412, code: 'rates_changed' },
      { status: 412, statusText: 'Precondition Failed' },
    );
    http.expectOne((req) => req.url === '/bff/rates/grid').flush({ data: grid('2026-12-01', '"v9"'), meta });
    fixture.detectChanges();

    expect(element().textContent).toContain('Someone else changed these rates');
  });

  it('refuses to apply when nothing is chosen', () => {
    page().applyBulk();
    fixture.detectChanges();

    http.expectNone('/bff/rates/grid');
    expect(element().textContent).toContain('Choose at least one thing to change.');
  });

  it('copies a pattern forward', () => {
    page().copyForm.patchValue({ source_from: '2026-12-07', source_to: '2026-12-13', until: '2027-01-31' });
    page().applyCopy();

    const request = http.expectOne('/bff/rates/grid/copy');
    expect(request.request.headers.get('If-Match')).toBe('"v1"');
    expect(request.request.body).toEqual(jasmine.objectContaining({ room_type_ids: ['std', 'dlx'], source_from: '2026-12-07', until: '2027-01-31' }));
    request.flush({ data: { cells_changed: 98, version: '"v2"' } });
    http.expectOne((req) => req.url === '/bff/rates/grid').flush({ data: grid('2026-12-01', '"v2"'), meta });
  });
});
