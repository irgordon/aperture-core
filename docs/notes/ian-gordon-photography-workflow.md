# Ian Gordon Photography — Client workflow

This is the studio’s planned operating procedure. The [changelog](../../CHANGELOG.md)
lists released capabilities. The [roadmap](../ROADMAP.md) tracks upcoming work.

## Client workflow

Solid arrows show the manual workflow. Dashed arrows show optional automation.
The photographer approves the booking and authorizes release in either case.

```mermaid
flowchart TD
    A([Client visits website]) --> B[WordPress inquiry page]
    B --> C[Google Forms]
    C --> D[Google Sheets]

    subgraph INTAKE["01 · Inquiry and project creation"]
        E[Review inquiry and availability]
        F[Create Aperture project]
        G[Send personalized proposal]
        E --> F --> G
    end

    D --> E
    D -. Apps Script import .-> F

    subgraph BOOKING["02 · Agreement and booking"]
        H[Square contract]
        I[Square invoice and deposit]
        J{Agreement signed, deposit received and date confirmed?}
        K[Confirm booking in Aperture]
        L[Await outstanding requirements]
        H --> I --> J
        J -->|Yes| K
        J -->|No| L
        L --> J
    end

    G --> H

    subgraph SESSION["03 · Photography and proofing"]
        M[Send session instructions]
        N[Photography session]
        O[Prepare watermarked proofs]
        P[Publish private Aperture gallery]
        Q[Client selects favorites and adds notes]
        R[Client confirms selection]
        S[Lock approved selection revision]
        M --> N --> O --> P --> Q --> R --> S
    end

    K --> M

    subgraph PRODUCTION["04 · Editing and payment"]
        T[Edit approved photographs]
        U[Prepare external gallery]
        V[Square balance payment]
        W[Verify invoice and payment status]
        T --> U
        V --> W
        V -. Webhook and invoice lookup .-> W
    end

    S --> T
    S --> V

    subgraph RELEASE["05 · Delivery authorization"]
        X{All release conditions satisfied?}
        Y[Hold delivery and resolve issue]
        Z[Photographer authorizes release]
        X -->|No| Y
        Y --> X
        X -->|Yes| Z
    end

    U --> X
    W --> X

    subgraph DELIVERY["06 · Final delivery"]
        AA[Publish private gallery link in Aperture]
        AB[External gallery management service]
        AC{Separate full-resolution delivery required?}
        AD[Send restricted download link through Gmail]
        AE[Confirm all promised deliverables]
        AA --> AB --> AC
        AC -->|Yes| AD --> AE
        AC -->|No| AE
    end

    Z --> AA

    subgraph CLOSEOUT["07 · Project closeout"]
        AF[Send thank-you and optional review request]
        AG[Record delivery and expiry dates]
        AH[Close project in Aperture]
        AI([Project complete])
        AF --> AG --> AH --> AI
    end

    AE --> AF

    classDef aperture fill:#E1F2ED,stroke:#06685E,color:#124D45
    classDef external fill:#E8F1FA,stroke:#1E5B91,color:#17466B
    classDef manual fill:#FFF1DD,stroke:#8C500F,color:#74420D
    classDef decision fill:#EEE9FA,stroke:#5845A1,color:#463581
    classDef hold fill:#FCEDE9,stroke:#9C352B,color:#852E25
    classDef terminal fill:#122D3C,stroke:#122D3C,color:#FFFFFF

    class F,K,P,Q,R,S,AA,AG,AH aperture
    class B,C,D,H,I,V,AB external
    class E,G,M,N,O,T,U,W,Z,AD,AE,AF manual
    class J,X,AC decision
    class L,Y hold
    class A,AI terminal
```

### Legend

| Color | Meaning |
| --- | --- |
| Green | Aperture Core |
| Blue | External platform |
| Amber | Photographer action |
| Purple | Decision or verification |
| Red | Hold requiring resolution |
| Navy | Start or completion |

## Delivery authorization

Use the [release conditions](../INVARIANTS.md) before sharing either the
gallery or a separate file transfer. After resolving a hold, start again
at the first decision.

```mermaid
flowchart TD
    A([Evaluate delivery]) --> B{Client identity and access valid?}
    B -->|Yes| C{Agreement signed?}
    C -->|Yes| D{Current selection approved?}
    D -->|Yes| E{Editing complete and finals matched?}
    E -->|Yes| F{Balance settled?}
    F -->|Yes| G{Free of payment holds and disputes?}
    G -->|Yes| H{Private delivery destination ready?}
    H -->|Yes| I{Photographer authorizes release?}

    B -->|No| J
    C -->|No| J
    D -->|No| J
    E -->|No| J
    F -->|No| J
    G -->|No| J
    H -->|No| J
    I -->|No| J

    J[Hold delivery]
    J --> K[Resolve outstanding requirements]
    K --> A

    I -->|Yes| L[Release authorized]
    L --> M[Publish private gallery link]
    M --> N[Complete any separate file delivery]
    N --> O([Delivery confirmed])

    classDef decision fill:#EEE9FA,stroke:#5845A1,color:#463581
    classDef hold fill:#FCEDE9,stroke:#9C352B,color:#852E25
    classDef approved fill:#E1F2ED,stroke:#06685E,color:#124D45
    classDef terminal fill:#122D3C,stroke:#122D3C,color:#FFFFFF

    class B,C,D,E,F,G,H,I decision
    class J,K hold
    class L,M,N approved
    class A,O terminal
```

> **External access limitation** — Aperture controls when the client sees
> the link. Once shared, the external gallery management service controls
> access. Revoke access with the service as well as hiding the link in Aperture.

## Working manually

1. **Inquiry.** Embed Google Forms on the WordPress inquiry page. Keep the
   response in Google Sheets. Review availability and copy the inquiry into
   an Aperture draft with its response reference.
2. **Proposal.** Reply personally through Gmail. Confirm the proposed date
   and send the private session invitation. Use the same address throughout
   the project.
3. **Booking.** Send the Square contract and invoice. Save the contract
   reference, invoice ID and hosted link. Confirm the session date
   with the client. Verify the signature and deposit in Square before booking.
4. **Photography.** Send instructions through Gmail. After the shoot, export
   watermarked sRGB proofs from Lightroom or Photoshop within the
   [hosting limits](host-x10premium.md). Keep masters on studio storage.
5. **Approval.** Publish proofs in Aperture. The client selects favorites,
   leaves notes and confirms the selection. Edit against the approved revision.
   Show the remaining balance and Square invoice link on the session page.
6. **Release review.** Prepare a private collection with the external gallery
   management service. Match every final to the approved revision. Check the
   signed contract, full payment and any holds directly in Square. Confirm
   the [release conditions](../INVARIANTS.md) before authorizing either handoff.
7. **Delivery.** Reveal the gallery link on the session page and notify the
   client. If full-resolution files are promised, verify the available download
   size. When a separate transfer is needed, send a restricted Google Drive
   link to the client’s confirmed email address through Gmail. Record delivery
   separately from gallery publication.
8. **Closeout.** Confirm every promised handoff. Send a personal thank-you,
   download deadlines and an optional review request. Retain a separate copy
   of the finished images and set reminders for any manual access removal.

## Access and operating costs

If payment is reversed or access is withdrawn, hide the portal link, revoke
the gallery and any transfer access at their respective services, then record
confirmation. Track the portal deadline and provider expiry separately.

Aim for $0 in additional monthly subscriptions. Check storage, download size,
expiry controls and Workspace sharing permissions before promising delivery.
Payment processing fees remain separate. Chase handles banking outside Aperture.

## Optional automation

Google Apps Script can later import one draft per form response. Square
webhooks can prompt Aperture to retrieve the current invoice. Keep inquiry
acceptance and final release with Ian. Automate correspondence only after
the manual workflow is established.
