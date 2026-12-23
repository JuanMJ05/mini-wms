# Domain

The words used in the code, the database and the screens. Each term has one
meaning, and the same name is used everywhere.

Orders and shipments are described here as designed. They are built in later
phases; see the status table in the README.

## Glossary

### Product

Something the warehouse stores and sells. A product has a SKU (unique, chosen
by the business), an optional barcode (unique), a name, a unit price and a low
stock threshold. Prices are stored as integer cents.

A product with stock history is never deleted. It is archived: it stays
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
shipping address.

### Order

A request from a customer for quantities of products at agreed prices. An
order has lines (product, quantity, unit price), totals, and a copy of the
shipping address taken when the order was created, so later changes to the
customer do not rewrite old orders. An order comes from a user (manual) or
from Shopify (webhook).

### Shipment

The handover of a picked order to a carrier. A shipment has a carrier, a
tracking number and a status that the carrier updates over time. In this
project the carrier is simulated.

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
| shipped | A shipment with a tracking number exists. |

Rules:

- Reservation is all or nothing. If any line cannot be covered, no line is
  reserved and the order goes to `on_hold`.
- An order only moves forward along the arrows above. There is no state for
  cancelled orders.
- `shipped` is the final state. A shipped order counts as a sale.
