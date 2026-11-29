import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { NonNullableFormBuilder, ReactiveFormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';

import { toProblem } from '../../core/bff/problem';
import { RateCalendarChanges, RateGrid, RateGridDay, RatePlanRef } from '../../core/bff/types';
import { PageTitle } from '../../shared/ui/page-title';
import { fractionDigits, toMinor } from '../../shared/util/money';
import { addDays } from '../inventory/inventory.page';
import { RatesApi } from './rates.api';

type Keep<T extends string> = 'keep' | T;

interface Cell {
  row: number;
  col: number;
}

const WEEKDAYS = [
  { value: 1, label: 'Mon' },
  { value: 2, label: 'Tue' },
  { value: 3, label: 'Wed' },
  { value: 4, label: 'Thu' },
  { value: 5, label: 'Fri' },
  { value: 6, label: 'Sat' },
  { value: 7, label: 'Sun' },
];

/**
 * Rates grid (RTE-02, RTE-03, spec §8.2): prices and restrictions per room type and night for one
 * rate plan. Select cells (click, then shift-click), then change them in bulk or copy the
 * pattern forward. Changes carry the grid version as If-Match, so a stale screen cannot
 * overwrite someone else's edits.
 */
@Component({
  selector: 'pms-rate-grid-page',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [ReactiveFormsModule, RouterLink, PageTitle],
  templateUrl: './rate-grid.page.html',
})
export class RateGridPage {
  private readonly api = inject(RatesApi);
  private readonly fb = inject(NonNullableFormBuilder);

  protected readonly plans = signal<RatePlanRef[]>([]);
  protected readonly grid = signal<RateGrid | null>(null);
  protected readonly version = signal<string | null>(null);
  protected readonly from = signal<string | null>(null);
  protected readonly nights = signal(14);
  protected readonly loading = signal(true);
  protected readonly noPlans = signal(false);
  protected readonly error = signal<string | null>(null);
  protected readonly notice = signal<string | null>(null);
  protected readonly formError = signal<string | null>(null);
  protected readonly saving = signal<'bulk' | 'copy' | null>(null);

  protected readonly anchor = signal<Cell | null>(null);
  protected readonly focus = signal<Cell | null>(null);
  protected readonly selectedTypes = signal<Set<string>>(new Set());
  protected readonly weekdaysChosen = signal<Set<number>>(new Set(WEEKDAYS.map((d) => d.value)));

  protected readonly weekdays = WEEKDAYS;
  protected readonly windowSizes = [14, 31];
  protected readonly currency = computed(() => this.grid()?.currency ?? 'NGN');

  protected readonly bulkForm = this.fb.group({
    from: [''],
    to: [''],
    price: ['keep' as Keep<'set' | 'clear'>],
    price_value: [null as number | null],
    closed: ['keep' as Keep<'yes' | 'no'>],
    closed_to_arrival: ['keep' as Keep<'yes' | 'no'>],
    closed_to_departure: ['keep' as Keep<'yes' | 'no'>],
    min_stay: ['keep' as Keep<'set' | 'clear'>],
    min_stay_value: [2 as number | null],
    max_stay: ['keep' as Keep<'set' | 'clear'>],
    max_stay_value: [7 as number | null],
    min_advance_days: ['keep' as Keep<'set' | 'clear'>],
    min_advance_days_value: [1 as number | null],
    max_advance_days: ['keep' as Keep<'set' | 'clear'>],
    max_advance_days_value: [60 as number | null],
    reason: [''],
  });

  protected readonly copyForm = this.fb.group({
    source_from: [''],
    source_to: [''],
    until: [''],
  });

  private readonly priceFormat = computed(() => {
    const digits = fractionDigits(this.currency());
    return new Intl.NumberFormat(undefined, { minimumFractionDigits: 0, maximumFractionDigits: digits });
  });

  constructor() {
    this.load();
  }

  protected load(from = this.from(), planId = this.grid()?.rate_plan.id): void {
    this.loading.set(true);
    this.error.set(null);
    const start = from ?? new Date().toISOString().slice(0, 10);

    this.api.grid(start, addDays(start, this.nights() - 1), planId).subscribe({
      next: ({ grid, meta }) => {
        this.plans.set(meta.rate_plans);
        this.noPlans.set(false);

        // First visit: move to the business date once the server has told us what it is.
        if (from === null && grid.from !== grid.first_date) {
          this.from.set(grid.first_date);
          this.load(grid.first_date, grid.rate_plan.id);
          return;
        }

        const planChanged = this.grid()?.rate_plan.id !== grid.rate_plan.id;
        this.from.set(grid.from);
        this.grid.set(grid);
        this.version.set(grid.version);
        this.loading.set(false);

        if (planChanged) {
          this.clearSelection();
          this.selectedTypes.set(new Set(grid.rows.map((row) => row.room_type.id)));
          this.bulkForm.patchValue({ from: grid.first_date, to: addDays(grid.first_date, 6) });
          this.copyForm.patchValue({ source_from: grid.first_date, source_to: addDays(grid.first_date, 6), until: addDays(grid.first_date, 90) });
        }
      },
      error: (error: unknown) => {
        const problem = toProblem(error);
        this.loading.set(false);
        if (problem.code === 'no_rate_plans') {
          this.noPlans.set(true);
          return;
        }
        this.error.set(problem.detail ?? problem.title);
      },
    });
  }

  protected choosePlan(id: string): void {
    this.load(this.from(), id);
  }

  protected shift(direction: -1 | 1): void {
    const from = this.from();
    if (from) {
      this.load(addDays(from, direction * this.nights()));
    }
  }

  protected goToToday(): void {
    const grid = this.grid();
    if (grid) {
      this.load(grid.first_date);
    }
  }

  protected jumpTo(date: string): void {
    if (/^\d{4}-\d{2}-\d{2}$/.test(date)) {
      this.load(date);
    }
  }

  protected setWindow(nights: number): void {
    this.nights.set(nights);
    this.load();
  }

  // Selection -------------------------------------------------------------------------------

  /** Click selects one cell; shift-click (or shift+Enter) extends to a rectangle. */
  protected selectCell(row: number, col: number, extend: boolean): void {
    const grid = this.grid();
    if (!grid || grid.dates[col] < grid.first_date) {
      return;
    }

    if (extend && this.anchor()) {
      this.focus.set({ row, col });
    } else {
      this.anchor.set({ row, col });
      this.focus.set({ row, col });
    }

    const [rows, cols] = this.bounds();
    this.selectedTypes.set(new Set(grid.rows.slice(rows[0], rows[1] + 1).map((r) => r.room_type.id)));
    const from = grid.dates[cols[0]];
    const to = grid.dates[cols[1]];
    this.bulkForm.patchValue({ from, to });
    this.copyForm.patchValue({ source_from: from, source_to: to });
  }

  protected isSelected(row: number, col: number): boolean {
    if (!this.anchor()) {
      return false;
    }
    const [rows, cols] = this.bounds();
    return row >= rows[0] && row <= rows[1] && col >= cols[0] && col <= cols[1];
  }

  protected clearSelection(): void {
    this.anchor.set(null);
    this.focus.set(null);
  }

  protected toggleType(id: string, checked: boolean): void {
    this.selectedTypes.update((current) => {
      const next = new Set(current);
      if (checked) next.add(id);
      else next.delete(id);
      return next;
    });
  }

  protected toggleWeekday(day: number, checked: boolean): void {
    this.weekdaysChosen.update((current) => {
      const next = new Set(current);
      if (checked) next.add(day);
      else next.delete(day);
      return next;
    });
  }

  // Changes ----------------------------------------------------------------------------------

  protected applyBulk(): void {
    const grid = this.grid();
    const version = this.version();
    if (!grid || !version) {
      return;
    }

    const v = this.bulkForm.getRawValue();
    const changes: RateCalendarChanges = {};
    if (v.price === 'set') changes.price_minor = toMinor(v.price_value, this.currency());
    if (v.price === 'clear') changes.price_minor = null;
    for (const flag of ['closed', 'closed_to_arrival', 'closed_to_departure'] as const) {
      if (v[flag] !== 'keep') changes[flag] = v[flag] === 'yes';
    }
    for (const field of ['min_stay', 'max_stay', 'min_advance_days', 'max_advance_days'] as const) {
      if (v[field] === 'set') changes[field] = v[`${field}_value`];
      if (v[field] === 'clear') changes[field] = null;
    }

    const problem = this.checkSelection(Object.keys(changes).length === 0 ? 'Choose at least one thing to change.' : null);
    if (problem || (v.price === 'set' && changes.price_minor === null)) {
      this.formError.set(problem ?? 'Enter the price.');
      return;
    }

    const weekdays = [...this.weekdaysChosen()].sort();
    this.saving.set('bulk');
    this.formError.set(null);
    this.api
      .updateGrid(
        {
          rate_plan_id: grid.rate_plan.id,
          room_type_ids: [...this.selectedTypes()],
          from: v.from,
          to: v.to,
          weekdays: weekdays.length === 7 ? null : weekdays,
          changes,
          reason: v.reason.trim() || null,
        },
        version,
      )
      .subscribe({
        next: (result) => this.saved(result.cells_changed, result.version, 'Rates updated'),
        error: (error: unknown) => this.failed(error),
      });
  }

  protected applyCopy(): void {
    const grid = this.grid();
    const version = this.version();
    if (!grid || !version) {
      return;
    }

    const v = this.copyForm.getRawValue();
    const problem = this.checkSelection(!v.source_from || !v.source_to || !v.until ? 'Choose the pattern and the date to copy until.' : null);
    if (problem) {
      this.formError.set(problem);
      return;
    }

    this.saving.set('copy');
    this.formError.set(null);
    this.api
      .copyGrid(
        {
          rate_plan_id: grid.rate_plan.id,
          room_type_ids: [...this.selectedTypes()],
          source_from: v.source_from,
          source_to: v.source_to,
          until: v.until,
          reason: this.bulkForm.controls.reason.value.trim() || null,
        },
        version,
      )
      .subscribe({
        next: (result) => this.saved(result.cells_changed, result.version, 'Pattern copied'),
        error: (error: unknown) => this.failed(error),
      });
  }

  // Display ----------------------------------------------------------------------------------

  protected price(day: RateGridDay): string {
    return this.amount(day.price_minor);
  }

  /** Minor units shown in major units without the currency (the toolbar shows it). */
  protected amount(minor: number): string {
    return this.priceFormat().format(minor / 10 ** fractionDigits(this.currency()));
  }

  /** Short badges for a night's restrictions. */
  protected badges(day: RateGridDay): { text: string; title: string; tone: string }[] {
    const badges: { text: string; title: string; tone: string }[] = [];
    if (day.closed) badges.push({ text: 'Closed', title: 'Closed for sale', tone: 'bg-danger-soft text-danger-fg' });
    if (day.closed_to_arrival) badges.push({ text: 'CTA', title: 'Closed to arrival', tone: 'bg-warning-soft text-warning-fg' });
    if (day.closed_to_departure) badges.push({ text: 'CTD', title: 'Closed to departure', tone: 'bg-warning-soft text-warning-fg' });
    if (day.min_stay || day.max_stay) {
      const text = day.min_stay && day.max_stay ? `${day.min_stay}–${day.max_stay}n` : day.min_stay ? `≥${day.min_stay}n` : `≤${day.max_stay}n`;
      badges.push({ text, title: `Stay ${day.min_stay ? 'at least ' + day.min_stay : ''}${day.min_stay && day.max_stay ? ' and ' : ''}${day.max_stay ? 'at most ' + day.max_stay : ''} nights`, tone: 'bg-info-soft text-info-fg' });
    }
    if (day.min_advance_days || day.max_advance_days) {
      const text = day.min_advance_days && day.max_advance_days ? `${day.min_advance_days}–${day.max_advance_days}d` : day.min_advance_days ? `≥${day.min_advance_days}d` : `≤${day.max_advance_days}d`;
      badges.push({ text, title: 'Advance purchase (days before arrival)', tone: 'bg-neutral-soft text-neutral-fg' });
    }
    return badges;
  }

  protected cellLabel(roomType: string, day: RateGridDay): string {
    const parts = [`${roomType}, ${day.date}: ${this.price(day)} ${this.currency()}${day.is_override ? ' (override)' : ''}`];
    for (const badge of this.badges(day)) parts.push(badge.title);
    if (day.available !== null) parts.push(`${day.available} left`);
    return parts.join(', ');
  }

  protected weekday(date: string): string {
    return new Date(`${date}T00:00:00Z`).toLocaleDateString(undefined, { weekday: 'short', timeZone: 'UTC' });
  }

  protected dayOfMonth(date: string): string {
    return new Date(`${date}T00:00:00Z`).toLocaleDateString(undefined, { day: 'numeric', month: 'short', timeZone: 'UTC' });
  }

  /** Hotel weekends: Friday and Saturday nights. */
  protected isWeekend(date: string): boolean {
    const day = new Date(`${date}T00:00:00Z`).getUTCDay();
    return day === 5 || day === 6;
  }

  private bounds(): [[number, number], [number, number]] {
    const a = this.anchor()!;
    const f = this.focus() ?? a;
    return [
      [Math.min(a.row, f.row), Math.max(a.row, f.row)],
      [Math.min(a.col, f.col), Math.max(a.col, f.col)],
    ];
  }

  private checkSelection(problem: string | null): string | null {
    if (this.selectedTypes().size === 0) return 'Choose at least one room type.';
    return problem;
  }

  private saved(cells: number, version: string, what: string): void {
    this.saving.set(null);
    this.version.set(version);
    // Clear the highlight so the result (overrides, badges) is visible; the form keeps its values.
    this.clearSelection();
    this.notice.set(cells === 0 ? 'Nothing needed changing.' : `${what} on ${cells} room-type ${cells === 1 ? 'night' : 'nights'}.`);
    this.load();
  }

  private failed(error: unknown): void {
    this.saving.set(null);
    const problem = toProblem(error);
    if (problem.status === 412) {
      this.formError.set('Someone else changed these rates while you were editing. The grid has been reloaded: check it and apply again.');
      this.load();
      return;
    }
    this.formError.set(problem.errors?.map((e) => e.message).join(' ') || problem.detail || 'The change could not be saved.');
  }
}
