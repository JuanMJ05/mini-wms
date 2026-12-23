# Domain

The words used in the code, the database and the screens. Each term has one
meaning, and the same name is used everywhere.

## Glossary

### Product

Something the warehouse stores and sells. A product has a SKU (unique, chosen
by the business), an optional barcode (unique), a name, a unit price and a low
stock threshold. Prices are stored as integer cents.

A product with orders or stock history is never deleted. It is archived: it stays
visible in the history and cannot receive stock. Stock it already has can
still be moved, and it can still be corrected by adjustment, up or down.

### Location

A place in the warehouse where stock is kept, usually a bin on a rack. A
location has a short code such as `A-01-03`. A location that still holds stock
cannot be deactivated. An inactive location cannot receive stock or be the
destination of a transfer, but its count can still be corrected by adjustment,
up or down.

### Stock

How much of a product is in a location right now. There is one balance per
product and location, with two numbers:

- **on hand**: units physically in the location.
- **reserved**: units promised to an order but not yet picked.

**Available** is on hand minus reserved. It is what can still be promised,
moved or adjusted away. On hand never goes below zero, and reserved never
exceeds on hand.

### Stock movement

One line in the stock ledger. A balance is never edited directly: every
change writes a movement and updates the balance in the same database
transaction. Movements are never changed or deleted, so for every product and
location the balance equals the sum of its movements.

| Type | On hand | Reserved | Notes |
| ---- | ------- | -------- | ----- |
| receive | +q | | Goods arrive in a location. |
| adjust | +q or -q | | A correction after a count. A reason is required. |
| transfer | -q and +q | | Two lines, one per location. Each names the other location. |
| reserve | | +q | Stock is promised to an order. |
| pick | -q | -q | Reserved stock leaves the location for an order. |

### Low stock

A product is low on stock when it is active, its threshold is above zero and
its total available quantity is at or below the threshold. A threshold of zero
turns the alert off.

### Lot

A group of units of one product received together, with a lot number and an
expiry date. Lots are not built yet. When they are, a stock balance will be
kept per product, location and lot, and picking will take the lot that
expires first.

### Customer

A person or company that buys. A customer has a name, contact details and a
shipping address. A customer with orders cannot be deleted.

### Order

A request from a customer for quantities of products at agreed prices. An
order has lines (product, quantity, unit price), totals, and a copy of the
shipping address taken when the order was created, so later changes to the
customer do not rewrite old orders. An order comes from a user (manual) or
from Shopify (webhook). Every order has a number such as `SO-000012`.

### Order line

One product on an order, with a quantity and the unit price agreed for it. The
SKU and name are copied onto the line when the order is created. An order has
one line per product. At most 100 lines can be entered on one order. A product
is named by its SKU or barcode, compared without case or accents.

### Reservation

Holding stock for an order so that nothing else can take it. It covers every
line or none. Reserved units stay in their location until they are picked.

### Allocation

The part of a reservation that says from which location, and how many units,
an order line will be picked.

### Webhook event

One delivery received from Shopify, stored before it is processed. It is
`received` (not processed yet), `processed` (with its order) or `failed` (with
a short reason, and it can be retried). If Shopify sends the same delivery
again while it is still `received`, it is processed then. Its payload holds personal data and is
never shown or logged.

### Shipment

The handover of a picked order to a carrier. An order has at most one
shipment, with all of its units. A shipment has a carrier, a tracking number,
a status, and the times it was created, last synced and delivered.

### Tracking event

One line of a parcel's history as the carrier reports it: a status, a short
description and the time it happened. Each is stored once, however often the
tracking is read.

### Carrier

The company that transports the parcel. The application talks to it through
one interface with two operations: create a shipment, with the order number as
the reference so that asking twice gives the same parcel, and read the
tracking. The only carrier in this project is simulated: nothing is sent, and
a parcel moves on as time passes.

## Order state machine

```
            stock is short
   new ---------------------> on_hold
    |                            |
    | all lines reserved         | reservation retried
    v                            | and all lines reserved
 reserved <----------------------+
    |
    | all reserved stock picked
    v
  picked
    |
    | shipment created
    v
 shipped
```

| State | Meaning |
| ----- | ------- |
| new | The order exists. No stock is reserved. |
| on_hold | Reservation was tried and at least one line could not be covered. Nothing is reserved. |
| reserved | Every line is fully reserved in specific locations. |
| picked | The reserved stock has left its locations. |
| shipped | The order has left the warehouse and has a shipment with a tracking number. |

Rules:

- Reservation is all or nothing. If any line cannot be covered, no line is
  reserved and the order goes to `on_hold`.
- An order only moves forward along the arrows above. There is no state for
  cancelled orders.
- A new order is reserved at once. It stays `new` only if that step could not
  run, for example after a webhook; it can then be reserved by hand.
- Orders on hold are retried oldest first, after goods are received or on
  request. Every one gets a try. One that is still short stays on hold, so a
  smaller, newer order can be reserved before it.
- An order becomes `shipped` when its shipment is saved, in the same database
  transaction. The carrier is asked first; if it cannot answer, or the save
  fails, the order stays `picked` and can be shipped again.
- `shipped` is the final state. A shipped order counts as a sale.

## Shipment status

```
 label_created --> in_transit --> out_for_delivery --> delivered
```

| Status | Meaning |
| ------ | ------- |
| label_created | The carrier has given a tracking number. |
| in_transit | The parcel is on its way. |
| out_for_delivery | It is due to arrive that day. |
| delivered | It has arrived. This is final. |

The status is the furthest one the carrier has reported: it never moves
backwards. The tracking is read by the sync script or by an admin. A sync that fails is tried again after 5 minutes,
then 10, 20 and so on up to 6 hours. After 10 failures in a row, or at once if
the carrier does not know the tracking number, the shipment is no longer
synced automatically and is shown as **needing attention**. That is not a
status: the last reported status stays, and a successful sync by hand puts the
shipment back on the schedule.
