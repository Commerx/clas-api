{{--
    What is waiting for a land owner today.

    Ported from views/mail/requests-notification.php. The Accept and Deny
    buttons are conditional: they pointed at the old web application, so they
    render only when somewhere is configured to serve them. With no base URL
    the message points at the app, which cannot break.
--}}
<x-mail.layout :subject="$subject">

<p>
    Hi {{ $ownerName }},
</p>

@if (count($requests) > 0)
    <p>
        You have <strong>{{ count($requests) }}</strong>
        {{ count($requests) === 1 ? 'request' : 'requests' }} waiting for a decision.
    </p>

    <table width="100%" border="0" cellspacing="0" cellpadding="6"
           style="border-collapse: collapse; margin-bottom: 24px;">
    <thead>
    <tr>
        <th align="left" style="border-bottom: 2px solid #DDDDDD;">Listing</th>
        <th align="left" style="border-bottom: 2px solid #DDDDDD;">Visitor</th>
        <th align="left" style="border-bottom: 2px solid #DDDDDD;">Date</th>
        @if ($actionUrlBase)
            <th align="center" style="border-bottom: 2px solid #DDDDDD;">Action</th>
        @endif
    </tr>
    </thead>
    <tbody>
    @foreach ($requests as $request)
        <tr>
            <td style="border-bottom: 1px solid #EEEEEE;">{{ $request->land_name }}</td>
            <td style="border-bottom: 1px solid #EEEEEE;">{{ $request->visitor_name }}</td>
            <td style="border-bottom: 1px solid #EEEEEE;">
                {{ date('M d, Y', strtotime((string) $request->request_date)) }}
            </td>
            @if ($actionUrlBase)
                <td align="center" style="border-bottom: 1px solid #EEEEEE;">
                    <a href="{{ $actionUrlBase }}?status=Accepted&amp;id={{ $request->request_id }}"
                       style="background-color: #28A745; padding: 6px 10px; border-radius: 4px;
                              font-size: 14px; color: #FFFFFF; text-decoration: none;
                              display: inline-block;">Accept</a>
                    &nbsp;
                    <a href="{{ $actionUrlBase }}?status=Declined&amp;id={{ $request->request_id }}"
                       style="background-color: #DC3545; padding: 6px 10px; border-radius: 4px;
                              font-size: 14px; color: #FFFFFF; text-decoration: none;
                              display: inline-block;">Decline</a>
                </td>
            @endif
        </tr>
    @endforeach
    </tbody>
    </table>

    @unless ($actionUrlBase)
        <p>Open the CLAS app to accept or decline them.</p>
    @endunless
@endif

@if (count($bookings) > 0)
    <p>
        You have <strong>{{ count($bookings) }}</strong> upcoming
        {{ count($bookings) === 1 ? 'booking' : 'bookings' }}.
    </p>

    <table width="100%" border="0" cellspacing="0" cellpadding="6"
           style="border-collapse: collapse;">
    <thead>
    <tr>
        <th align="left" style="border-bottom: 2px solid #DDDDDD;">Listing</th>
        <th align="left" style="border-bottom: 2px solid #DDDDDD;">Visitor</th>
        <th align="left" style="border-bottom: 2px solid #DDDDDD;">Date</th>
    </tr>
    </thead>
    <tbody>
    @foreach ($bookings as $booking)
        <tr>
            <td style="border-bottom: 1px solid #EEEEEE;">{{ $booking->land_name }}</td>
            <td style="border-bottom: 1px solid #EEEEEE;">{{ $booking->visitor_name }}</td>
            <td style="border-bottom: 1px solid #EEEEEE;">
                {{ date('M d, Y', strtotime((string) $booking->request_date)) }}
            </td>
        </tr>
    @endforeach
    </tbody>
    </table>
@endif

</x-mail.layout>
