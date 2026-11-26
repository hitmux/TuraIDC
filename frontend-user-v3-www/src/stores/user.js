import { defineStore } from "pinia";
import { ref, computed } from "vue";
import { clientAuthApi } from "@/api/auth";
import { logoutClientSession } from "@/app/runtime/session";
import { isLoggedIn as hasClientSession, removeSession } from "@/utils/auth";

export const useUserStore = defineStore("user", () => {
  const info = ref(null);

  const isLoggedIn = computed(() => !!info.value);

  async function fetchUserInfo() {
    if (!hasClientSession()) {
      info.value = null;
      return null;
    }

    try {
      const res = await clientAuthApi.info();
      info.value = res.data;
      return info.value;
    } catch (error) {
      if (!hasClientSession()) info.value = null;
      throw error;
    }
  }

  async function logout() {
    await logoutClientSession();
    info.value = null;
    removeSession();
  }

  return {
    info,
    isLoggedIn,
    fetchUserInfo,
    logout,
  };
});
