import { beforeEach, describe, expect, it, vi } from "vitest";
import { mount } from "@vue/test-utils";
import { defineComponent, nextTick, ref } from "vue";

const testState = {
    attendanceStoreMock: {
        fetchAllPaginated: vi.fn(),
        paginatedAttendances: ref([]),
        meta: ref({
            current_page: 1,
            last_page: 1,
            per_page: 10,
            total: 0,
        }),
        loading: ref(false),
        error: ref(null),
    },
    searchFilterState: {
        filters: {
            __v_isRef: true,
            value: { search: null },
        },
        fetchData: vi.fn(),
        handleSearch: vi.fn(),
        handleReset: vi.fn(),
        handlePageChange: vi.fn(),
        handlePerPageChange: vi.fn(),
    },
};

const { attendanceStoreMock, searchFilterState } = testState;
globalThis.__attendanceRecordListTestState = testState;

vi.mock("@/stores/attendance", () => ({
    useAttendanceStore: () => globalThis.__attendanceRecordListTestState.attendanceStoreMock,
}));

vi.mock("@/composables/useSearchFilter", () => ({
    useSearchFilter: () => globalThis.__attendanceRecordListTestState.searchFilterState,
}));

import AttendanceRecordList from "@/views/admin/attendance/AttendanceRecordList.vue";

const flushAsync = async () => {
    await nextTick();
    await Promise.resolve();
    await nextTick();
};

const factory = () =>
    mount(AttendanceRecordList, {
        global: {
            stubs: {
                SearchFilter: {
                    name: "SearchFilter",
                    props: ["search"],
                    template: '<button class="search-trigger" @click="$emit(\'search\')">Search</button>',
                },
                Pagination: defineComponent({ name: "Pagination", template: '<div class="pagination-stub"></div>' }),
                EmptyState: defineComponent({ name: "EmptyState", template: '<div class="empty-state-stub"></div>' }),
                StatusBadge: defineComponent({
                    name: "StatusBadge",
                    template: '<div class="status-badge-stub"></div>',
                }),
            },
        },
    });

describe("AttendanceRecordList smoke", () => {
    beforeEach(() => {
        vi.clearAllMocks();
        attendanceStoreMock.error.value = null;
        searchFilterState.fetchData.mockResolvedValue(undefined);
    });

    it("renders without crashing", () => {
        const wrapper = factory();
        expect(wrapper.exists()).toBe(true);
    });

    it("calls fetchData on mount", async () => {
        factory();
        await flushAsync();

        expect(searchFilterState.fetchData).toHaveBeenCalled();
    });

    it("forwards search interaction to handler", async () => {
        const wrapper = factory();
        await wrapper.find(".search-trigger").trigger("click");

        expect(searchFilterState.handleSearch).toHaveBeenCalled();
    });

    it("dismisses the store error and shows a later failure", async () => {
        attendanceStoreMock.error.value = "Attendance request failed";
        const wrapper = factory();
        expect(wrapper.get('[role="alert"] h4').text()).toBe("Unable to load attendance logs");
        expect(wrapper.get('[role="alert"]').text()).toContain("Attendance request failed");

        await wrapper.get('button[aria-label="Close"]').trigger("click");
        expect(attendanceStoreMock.error.value).toBe(null);
        expect(wrapper.find('[role="alert"]').exists()).toBe(false);

        attendanceStoreMock.error.value = "Later attendance request failed";
        await nextTick();
        expect(wrapper.get('[role="alert"] h4').text()).toBe("Unable to load attendance logs");
        expect(wrapper.get('[role="alert"]').text()).toContain("Later attendance request failed");
        wrapper.unmount();
    });

    it("keeps standardized list helpers with accessible page heading", () => {
        const wrapper = factory();

        expect(wrapper.find(".search-trigger").exists()).toBe(true);
        expect(wrapper.find(".empty-state-stub").exists()).toBe(true);
        const pageHeading = wrapper.find('[role="heading"][aria-level="1"]');
        expect(pageHeading.exists()).toBe(true);
        expect(pageHeading.text()).toBe("Attendance Logs");
        expect(pageHeading.classes()).toContain("sr-only");
        expect(wrapper.find("h1").exists()).toBe(false);
    });
});
