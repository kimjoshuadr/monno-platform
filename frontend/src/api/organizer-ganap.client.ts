import {api} from "./client.ts";
import {GanapAccountPayload, GenericDataResponse, IdParam, OrganizerGanapAccountResponse} from "../types.ts";

export const organizerGanapClient = {
    getAccount: async (organizerId: IdParam) => {
        const response = await api.get<GenericDataResponse<OrganizerGanapAccountResponse>>(
            `organizers/${organizerId}/ganap/account`,
        );
        return response.data.data;
    },

    /** An omitted secret keeps the stored one, so blank fields never clear it. */
    updateAccount: async (organizerId: IdParam, payload: GanapAccountPayload) => {
        const response = await api.put<GenericDataResponse<OrganizerGanapAccountResponse>>(
            `organizers/${organizerId}/ganap/account`,
            payload,
        );
        return response.data.data;
    },

    removeAccount: async (organizerId: IdParam) => {
        await api.delete(`organizers/${organizerId}/ganap/account`);
    },
};
