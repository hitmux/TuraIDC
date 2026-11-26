import {
  isClientLoggedIn,
  removeClientSession,
  isClientSessionExpired,
  initClientSessionActivityTracking,
  touchClientSessionActivity,
} from "@/app/runtime/session";

export const isLoggedIn = isClientLoggedIn;
export const removeSession = removeClientSession;
export const isSessionExpired = isClientSessionExpired;
export const touchSessionActivity = touchClientSessionActivity;
export const initSessionActivityTracking = initClientSessionActivityTracking;
export function getUserType() {
  return "client";
}
