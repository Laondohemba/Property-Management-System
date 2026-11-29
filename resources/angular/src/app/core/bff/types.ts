/**
 * BFF contract for the SPA.
 *
 * Response types are GENERATED from the Laravel DTOs into ./generated/bff.ts (spec ARC-11):
 * run `composer types` after changing a DTO or enum; a backend test fails if the committed
 * file is out of date. This file only gives them app-friendly names and adds the
 * hand-written request payloads and the generic envelope.
 */
import type {
  AmenityData,
  RateCalendarResultData,
  RateGridData,
  RateGridDayData,
  RateGridMetaData,
  RateGridRowData,
  RatePlanRefData,
  BalanceDue,
  CancellationPolicyData,
  DepositDue,
  DepositPolicyData,
  DepositType,
  MealPlan,
  OptionData,
  PenaltyType,
  PoliciesData,
  PoliciesMetaData,
  PolicyRefData,
  PricePreviewData,
  RatePlanData,
  RatePlanOptionsData,
  RatePlanPriceData,
  RoomTypeOptionData,
  TaxBreakdownData,
  TaxCalculation,
  TaxData,
  TaxLineData,
  TaxListMetaData,
  BedData,
  BedType,
  BlockType,
  BlockTypeOptionData,
  InventoryBlockData,
  InventoryDayData,
  InventoryGridData,
  InventoryMetaData,
  InventoryRowData,
  OverbookingResultData,
  DashboardTileData,
  OrganizationRefData,
  PageMetaData,
  Permission,
  PermissionGroupData,
  PropertyData,
  RecordStampsData,
  RoleData,
  RoleRefData,
  RoomData,
  RoomTypeData,
  RoomTypeImageData,
  SessionMetaData,
  SessionPropertyData,
  SessionUserData,
  StaffAssignmentData,
  StaffOptionsData,
  StaffUserData,
} from './generated/bff';

export type {
  AuditEntryData as AuditEntry,
  AuditLog,
  BedType,
  BedTypeOptionData,
  BlockType,
  DashboardData,
  HousekeepingStatus,
  OccupancyStatus,
  Permission,
  RoomListMetaData,
  RoomRangeMetaData,
  RoomTypeListMetaData,
  SessionData,
  StaffListMetaData,
  StaffResponseMetaData,
  StaffStatus,
} from './generated/bff';

/** The { data, meta } envelope every BFF response uses (spec §8.1). */
export interface BffEnvelope<TData, TMeta = Record<string, unknown>> {
  data: TData;
  meta?: TMeta;
}

// Generated response types under the names used across the app -------------

export type PageMeta = PageMetaData;
export type SessionUser = SessionUserData;
export type SessionOrganization = OrganizationRefData;
export type SessionRole = RoleRefData;
export type SessionProperty = SessionPropertyData;
export type SessionMeta = SessionMetaData;
export type Property = PropertyData;
export type DashboardTile = DashboardTileData;
export type Amenity = AmenityData;
export type Bed = BedData;
export type RoomType = RoomTypeData;
export type RoomTypeImage = RoomTypeImageData;
export type InventoryGrid = InventoryGridData;
export type InventoryRow = InventoryRowData;
export type InventoryDay = InventoryDayData;
export type InventoryMeta = InventoryMetaData;
export type InventoryBlock = InventoryBlockData;
export type BlockTypeOption = BlockTypeOptionData;
export type OverbookingResult = OverbookingResultData;
export type Option = OptionData;
export type Tax = TaxData;
export type TaxListMeta = TaxListMetaData;
export type TaxBreakdown = TaxBreakdownData;
export type TaxLine = TaxLineData;
export type CancellationPolicy = CancellationPolicyData;
export type DepositPolicy = DepositPolicyData;
export type Policies = PoliciesData;
export type PoliciesMeta = PoliciesMetaData;
export type PolicyRef = PolicyRefData;
export type RatePlan = RatePlanData;
export type RatePlanPrice = RatePlanPriceData;
export type RatePlanOptions = RatePlanOptionsData;
export type RoomTypeOption = RoomTypeOptionData;
export type PricePreview = PricePreviewData;
export type RateGrid = RateGridData;
export type RateGridRow = RateGridRowData;
export type RateGridDay = RateGridDayData;
export type RateGridMeta = RateGridMetaData;
export type RatePlanRef = RatePlanRefData;
export type RateCalendarResult = RateCalendarResultData;
export type { BalanceDue, DepositDue, DepositType, MealPlan, PenaltyType, TaxCalculation };
export type Room = RoomData;
export type StaffAssignment = StaffAssignmentData;
export type StaffUser = StaffUserData;
export type StaffOptions = StaffOptionsData;
export type PermissionGroup = PermissionGroupData;
export type RoleDetail = RoleData;
export type RecordStamps = RecordStampsData;

// Request payloads (validated by Laravel Form Requests) -----------------------

export type PropertyInput = Omit<Property, 'id' | 'business_date' | 'updated_at' | 'stamps'>;

export interface RoomTypeInput {
  name: string;
  code: string;
  description: string | null;
  base_occupancy: number;
  max_adults: number;
  max_children: number;
  max_occupancy: number;
  bed_configuration: { type: BedType | string; count: number }[];
  amenity_ids: string[];
  sort_order: number;
  is_active: boolean;
}

export interface RoomInput {
  room_type_id: string;
  number: string;
  floor: string | null;
  notes: string | null;
  sort_order: number;
  is_active: boolean;
}

export interface RoomRangeInput {
  room_type_id: string;
  floor: string | null;
  prefix: string | null;
  from: number;
  to: number;
}

export interface RoleInput {
  label: string;
  description: string | null;
  permissions: Permission[];
  requires_two_factor: boolean;
}

export interface InventoryBlockInput {
  room_type_id: string;
  type: BlockType;
  quantity: number;
  /** First night, YYYY-MM-DD. */
  from_date: string;
  /** Last night (inclusive), YYYY-MM-DD. */
  to_date: string;
  reason: string;
  /** ISO-8601; the block is released automatically at this time. */
  expires_at: string | null;
}

export interface OverbookingInput {
  room_type_id: string;
  from: string;
  to: string;
  allowance: number;
  /** ISO weekdays (1 = Monday … 7 = Sunday); null for every night. */
  weekdays: number[] | null;
}

export interface TaxInput {
  name: string;
  code: string;
  calculation: TaxCalculation;
  /** Percentage, e.g. "7.5"; only for percentage taxes. */
  rate: string | null;
  /** Minor units of the property currency; only for fixed fees. */
  amount_minor: number | null;
  is_inclusive: boolean;
  sort_order: number;
  is_active: boolean;
}

export interface CancellationPolicyInput {
  name: string;
  free_cancellation_hours: number | null;
  penalty_type: PenaltyType;
  penalty_nights: number | null;
  penalty_percent: string | null;
  penalty_amount_minor: number | null;
  no_show_type: PenaltyType;
  no_show_nights: number | null;
  no_show_percent: string | null;
  no_show_amount_minor: number | null;
  guest_text: string | null;
  is_active: boolean;
}

export interface DepositPolicyInput {
  name: string;
  deposit_type: DepositType;
  deposit_percent: string | null;
  deposit_nights: number | null;
  deposit_amount_minor: number | null;
  deposit_due: DepositDue;
  due_days_before_arrival: number | null;
  requires_card_guarantee: boolean;
  balance_due: BalanceDue;
  guest_text: string | null;
  is_active: boolean;
}

export interface RatePlanPriceInput {
  room_type_id: string;
  base_price_minor: number;
  extra_adult_minor: number;
  extra_child_minor: number;
}

export interface RatePlanInput {
  name: string;
  code: string;
  description: string | null;
  meal_plan: MealPlan;
  cancellation_policy_id: string | null;
  deposit_policy_id: string | null;
  min_price_minor: number | null;
  max_price_minor: number | null;
  sort_order: number;
  is_active: boolean;
  tax_ids: string[];
  prices: RatePlanPriceInput[];
  /** Recorded with any price change (rate audit, RTE-09). */
  change_reason: string | null;
}

/** Fields a bulk rate change may set; a key that is absent is left as it is (RTE-02, RTE-03). */
export interface RateCalendarChanges {
  /** Sets the night's price override; null clears it (back to the plan's base price). */
  price_minor?: number | null;
  closed?: boolean;
  closed_to_arrival?: boolean;
  closed_to_departure?: boolean;
  min_stay?: number | null;
  max_stay?: number | null;
  min_advance_days?: number | null;
  max_advance_days?: number | null;
}

export interface RateGridUpdateInput {
  rate_plan_id: string;
  room_type_ids: string[];
  from: string;
  to: string;
  /** ISO weekdays (1 = Monday … 7 = Sunday); null for every night. */
  weekdays: number[] | null;
  changes: RateCalendarChanges;
  reason: string | null;
}

export interface RateGridCopyInput {
  rate_plan_id: string;
  room_type_ids: string[];
  source_from: string;
  source_to: string;
  until: string;
  reason: string | null;
}
