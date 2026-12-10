{{--
    The overnight job report.

    Only figures with a recorded timestamp appear. Expiring a request and
    sending a thank-you note leave none, so they are named as unmeasured
    rather than shown as a zero that means something else.
--}}
<x-mail.layout :subject="$subject">

<p>Overnight jobs for <strong>{{ $report['date'] }}</strong>.</p>

<table width="100%" border="0" cellspacing="0" cellpadding="6"
       style="border-collapse: collapse;">
<tbody>
<tr>
    <td style="border-bottom: 1px solid #EEEEEE;">Renewals attempted</td>
    <td align="right" style="border-bottom: 1px solid #EEEEEE;">
        <strong>{{ $report['renewals']['attempted'] }}</strong>
    </td>
</tr>
<tr>
    <td style="border-bottom: 1px solid #EEEEEE;">&nbsp;&nbsp;approved</td>
    <td align="right" style="border-bottom: 1px solid #EEEEEE;">
        {{ $report['renewals']['approved'] }} &mdash; ${{ $report['renewals']['taken'] }}
    </td>
</tr>
<tr>
    <td style="border-bottom: 1px solid #EEEEEE;">&nbsp;&nbsp;declined</td>
    <td align="right" style="border-bottom: 1px solid #EEEEEE;">
        {{ $report['renewals']['declined'] }}
    </td>
</tr>
<tr>
    <td style="border-bottom: 1px solid #EEEEEE;">Subscriptions expired</td>
    <td align="right" style="border-bottom: 1px solid #EEEEEE;">{{ $report['expiries'] }}</td>
</tr>
<tr>
    <td style="border-bottom: 1px solid #EEEEEE;">Renewal reminders sent</td>
    <td align="right" style="border-bottom: 1px solid #EEEEEE;">
        {{ $report['renewal_reminders'] }}
    </td>
</tr>
<tr>
    <td style="border-bottom: 1px solid #EEEEEE;">Confirmation reminders sent</td>
    <td align="right" style="border-bottom: 1px solid #EEEEEE;">
        {{ $report['confirmation_reminders'] }}
    </td>
</tr>
<tr>
    <td style="border-bottom: 1px solid #EEEEEE;">Stripe events received</td>
    <td align="right" style="border-bottom: 1px solid #EEEEEE;">
        {{ $report['stripe_events'] }}
    </td>
</tr>
</tbody>
</table>

<p style="font-size: 13px; color: #666666;">
    Request expiry and visit thank-you notes are not counted: neither records
    when it ran, so any number here would be a guess.
</p>

</x-mail.layout>
