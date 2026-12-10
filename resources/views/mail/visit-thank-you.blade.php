{{--
    The thank-you after a visit, with the two review links.

    Ported from views/mail/app-review-email.php. The buttons are tables
    rather than styled divs for the same reason as the code chip in the
    reset mail: a table cell is the one container Outlook renders padding on
    reliably.

    The blind copy to an individual's personal address is not carried over.
--}}
<x-mail.layout :subject="$subject">

<p>
    Hello {{ $requesterName }},
</p>

<p>
    Thank you for visiting <strong>{{ $propertyName }}</strong>. We hope you
    enjoyed the experience.
</p>

<table border="0" cellspacing="0" cellpadding="0" width="100%">
<tbody>
<tr>
<td align="center" bgcolor="#FFCA05" style="padding: 15px;">
    <a href="https://search.google.com/local/writereview?placeid=ChIJ_UTWiXhxcVMRFEo8-pTmc64"
       style="color: #292929; text-decoration: none; font-size: 14px; font-weight: 700;"
       target="_blank" rel="noopener">Review CanadianLandAccess.com on Google &rarr;</a>
</td>
</tr>
<tr><td style="height: 8px; line-height: 8px;">&nbsp;</td></tr>
<tr>
<td align="center" bgcolor="#FFCA05" style="padding: 15px;">
    <a href="https://www.facebook.com/CLASCANADA/"
       style="color: #292929; text-decoration: none; font-size: 14px; font-weight: 700;"
       target="_blank" rel="noopener">Like and follow us on Facebook &rarr;</a>
</td>
</tr>
</tbody>
</table>

<p>
    If anything about your visit was not as you expected, reply to this email
    and tell us &mdash; it is the fastest way for us to put it right.
</p>

</x-mail.layout>
