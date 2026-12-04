import {useQuery} from "@tanstack/react-query";
import {organizerGanapClient} from "../api/organizer-ganap.client.ts";
import {IdParam} from "../types.ts";

export const GET_GANAP_ACCOUNT_QUERY_KEY = 'getGanapAccount';

export const useGetGanapAccount = (organizerId: IdParam) => {
    return useQuery({
        queryKey: [GET_GANAP_ACCOUNT_QUERY_KEY, organizerId],
        queryFn: async () => await organizerGanapClient.getAccount(organizerId),
        retry: false,
        staleTime: 15_000,
        enabled: !!organizerId,
    });
}
