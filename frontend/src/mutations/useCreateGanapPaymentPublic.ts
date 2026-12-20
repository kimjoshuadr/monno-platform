import {useMutation} from "@tanstack/react-query";
import {orderClientPublic} from "../api/order.client.ts";
import {IdParam} from "../types.ts";

export const useCreateGanapPaymentPublic = () => {
    return useMutation({
        mutationFn: ({eventId, orderShortId}: {eventId: IdParam, orderShortId: IdParam}) =>
            orderClientPublic.createGanapPayment(Number(eventId), String(orderShortId)),
    });
}
