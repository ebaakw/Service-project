/**
 * Phase 01 — Booking Confirmation & Company Escalation
 * Final Backend API / Realtime / FCM contracts for mobile apps.
 *
 * Source of truth: OrderResource + BookingConfirmed / BookingEscalatedToCompany
 * + OrderAwaitingCompanyConfirmation / OrderStatusForCustomer.
 */

export type BookingConfirmationState =
  | 'awaiting_technician'
  | 'escalated_to_company'
  | 'confirmed';

export type BookingEscalationStatus =
  | 'none'
  | 'pending_company'
  | 'resolved'
  | 'escalated_to_platform';

export type BookingConfirmedByRole = 'technician' | 'company' | 'platform';

export type PaymentStatusValue = 'pending' | 'paid' | 'failed' | 'refunded' | string;

export interface OrderConfirmedBy {
  id: number;
  name: string | null;
  role: BookingConfirmedByRole | null;
}

/**
 * Nested confirmation block. Use `state` only for booking-confirmation UI.
 * Actor object is NOT here — use root `order.confirmed_by`.
 */
export interface OrderConfirmationBlock {
  state: BookingConfirmationState | null;
  state_label: string | null;
  escalation_status: BookingEscalationStatus | null;
  escalation_status_label: string | null;
  escalated_at: string | null;
  /** Always null for customer API. Technician/company may receive the reason. */
  escalation_reason: string | null;
  escalation_handled_at: string | null;
  platform_escalated_at: string | null;
  /** Role mirror only — NOT the actor object. */
  confirmed_by_role: BookingConfirmedByRole | null;
  confirmed_by_role_label: string | null;
  confirmation_response_seconds: number | null;
  waiting_seconds: number | null;
  response_deadline_minutes: number;
  response_deadline_at: string | null;
  company_processing_deadline_minutes: number;
  company_processing_deadline_at: string | null;
}

export interface InspectionPaymentBanner {
  show: boolean;
  tone: 'info' | 'warning' | 'success' | string;
  icon: string;
  title: string;
  message: string;
  badge: string;
}

export interface OrderPayment {
  id: number;
  ulid?: string;
  payment_type: 'inspection_fee' | 'final_invoice' | string;
  payment_status: PaymentStatusValue;
  amount?: string;
  currency?: string;
  paid_at: string | null;
}

/**
 * Trusted inspection-fee payment proof (customer + technician).
 * Do NOT use confirmation.state, inspection_paid_banner.show, or status alone.
 */
export function isInspectionFeePaid(order: {
  inspection_payment_status?: string | null;
  inspection_paid_at?: string | null;
  payments?: OrderPayment[] | null;
}): boolean {
  if (order.inspection_payment_status === 'paid' && order.inspection_paid_at) {
    return true;
  }

  return (order.payments ?? []).some(
    (p) => p.payment_type === 'inspection_fee' && p.payment_status === 'paid',
  );
}

/** Customer app: ignore this flag — always false for customer viewers. */
export type CustomerAwaitingTechnicianResponse = false;

export interface Phase01CustomerOrderSlice {
  id: number;
  status: string;
  /** Trusted paid field #1 */
  inspection_payment_status: PaymentStatusValue | null;
  /** Trusted paid field #2 */
  inspection_paid_at: string | null;
  /** Trusted paid field #3 (when loaded) */
  payments?: OrderPayment[];
  /** Booking confirmation UI only */
  confirmation: OrderConfirmationBlock;
  /**
   * Always false for customer. Do not drive UI from this.
   * Technician sound flag only.
   */
  awaiting_technician_response: CustomerAwaitingTechnicianResponse | boolean;
  /** Authoritative confirmer actor — root only */
  confirmed_by: OrderConfirmedBy | null;
  /** Optional display copy — not proof of payment */
  inspection_paid_banner: InspectionPaymentBanner | null;
}

/** Customer Reverb private channels */
export type CustomerRealtimeChannel =
  | `private-customer.${number}`
  | `private-order.${number}`;

/** Customer Phase 01 realtime events to handle */
export type CustomerPhase01RealtimeEvent =
  | 'booking.confirmed'
  | 'booking.escalated-to-company';

export interface BookingConfirmedRealtimePayload {
  order_id: number;
  order_ulid: string;
  order_number: string;
  company_id: number;
  technician_id: number | null;
  status: string;
  confirmation_state: 'confirmed' | string;
  confirmed_by_role: BookingConfirmedByRole;
  confirmed_at: string | null;
  awaiting_technician_response: false;
}

export interface BookingEscalatedToCompanyRealtimePayload {
  order_id: number;
  order_ulid: string;
  order_number: string;
  company_id: number;
  technician_id: number | null;
  status: string;
  confirmation_state: 'escalated_to_company' | string;
  escalation_status: BookingEscalationStatus | string;
  escalated_at: string | null;
  awaiting_technician_response: false;
  /** Never present on realtime payload */
  escalation_reason?: never;
}

/** Customer FCM data contracts */
export interface CustomerBookingAwaitingCompanyConfirmationFcmData {
  type: 'booking_awaiting_company_confirmation';
  order_id: string;
}

export interface CustomerOrderAcceptedFcmData {
  type: 'order_status';
  order_id: string;
  new_status: 'accepted';
}
