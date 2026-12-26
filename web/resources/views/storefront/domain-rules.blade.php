@extends('layouts.storefront')

{{--
    The rules and procedures the registries have registrars publish (P53): advice before registering a .fi or .ax name
    (Act 917/2014 § 166 and § 170, M68 § 3.3), how to get the transfer keys (M68 §§ 3.7-3.8), how holder details are
    kept right and who may see them (§ 170 points 8-11), who the registrar of other endings is (ICANN RAA 3.12), and
    the registrants' rights ICANN has resellers link to. The section on WHOIS privacy (P67) says what ICANN's
    specification on privacy and proxy services wants published (RAA, section 2 of that specification): the price, who
    provides it, how to report abuse, what is passed on, when it ends, when a holder is made known, and where to get help.
--}}
@section('title', __('Domain rules').' · '.config('app.name'))

@section('content')
    <section class="page">
        <div class="wrap rules">
            <h1>{{ __('Domain rules') }}</h1>
            <p class="lede">{{ __('What to know before you register a name, how to move it, and how we keep the holder’s details right.') }}</p>

            <h2 id="before">{{ __('Before you register a .fi or .ax name') }}</h2>
            <p>{{ __('A name has 2 to 63 characters: the letters a–z, the digits 0–9 and the hyphen, which can’t come first or last. A .fi name can’t start with “xn--”, and may also use these letters: á â ä å č đ ǥ ǧ ǩ ŋ õ ö š ŧ ž ʒ ǯ. Our search offers å, ä and ö; ask us for the others.') }}</p>
            <p>{{ __('A name with such letters is written in the internet’s own form, which starts with “xn--”, and some programs show it that way. Consider registering the plain form too, such as ääkkönen.fi and aakkonen.fi.') }}</p>
            <p>{{ __('The name must not be the same as someone else’s protected name or trademark, unless you have a lawful reason to use it, and must not resemble one if the aim is to profit from it or to harm its owner. Protected are names in the Finnish trade, association, foundation and party registers, trademarks in the Finnish and EU registers, the names of public bodies, and protected geographical names of products.') }}</p>
            <p>{{ __('Check the registers before you register:') }}</p>
            <ul>
                <li><a href="https://www.prh.fi/" rel="noopener">{{ __('The Finnish Patent and Registration Office (PRH): companies, associations and trademarks') }}</a></li>
                <li><a href="https://www.euipo.europa.eu/" rel="noopener">{{ __('The EU Intellectual Property Office (EUIPO): EU trademarks') }}</a></li>
                <li><a href="https://ec.europa.eu/agriculture/eambrosia/geographical-indications-register/" rel="noopener">{{ __('eAmbrosia: the EU register of geographical indications') }}</a></li>
            </ul>
            <p>{{ __('You answer for the name being lawful. Traficom can remove a .fi name registered against these rules.') }}</p>

            <h2 id="keys">{{ __('Moving a domain: the transfer keys') }}</h2>
            <p>{{ __('To move a domain to another registrar you need its transfer code, called the registrar transfer key for .fi. It is on the domain’s page in your account. You can also ask us for it in writing, and we give it within five working days.') }}</p>
            <p>{{ __('To give a domain to another holder, go to its page in your account, or ask us in writing: then we check that you may do so. For .fi, Traficom emails the holder transfer key to the present holder. Once the key is entered in your account the domain has its new holder within minutes, and within five working days if you send us the key.') }}</p>

            <h2 id="details">{{ __('Keeping the holder’s details right') }}</h2>
            <p>{{ __('The law and the registries require the holder’s details to be correct and current. This is how we see to it:') }}</p>
            <ul>
                <li>{{ __('Every account’s email address is confirmed with a link before it can order.') }}</li>
                <li>{{ __('Finnish personal identity codes and business IDs are checked to be valid, and phone numbers to be real numbers.') }}</li>
                <li>{{ __('A .fi or .ax holder’s email address is confirmed with a link, because the registry sends legal notices there.') }}</li>
                <li>{{ __('Once a year we email the details the registries have and ask you to confirm or correct them.') }}</li>
            </ul>
            <p>{{ __('Correct the address or phone yourself in your account under Holder details, and tell us within seven days of any other change. Wrong or false details can lead to a domain being removed or its registration cancelled.') }}</p>

            <h2 id="data">{{ __('Who has the details, and who can see them') }}</h2>
            <p>{{ implode(' ', \App\Storefront\Registrars::whoGetsTheDetails()) }}</p>
            <p>{{ __('Every domain has a public record, called WHOIS, that anyone can look up. What it says about the holder depends on the ending:') }}</p>
            <ul>
                @foreach (\App\Whois\PrivacyTexts::whatIsPublished() as $sentence)
                    <li>{{ $sentence }}</li>
                @endforeach
            </ul>
            <p>{{ __('We publish nothing ourselves.') }}</p>

            @if ($privacy)
                <h2 id="privacy">{{ __('WHOIS privacy') }}</h2>
                <p>{{ __('For most endings registered through Dynadot you decide whether the public record shows the holder. With WHOIS privacy on, it shows nothing about them. It costs nothing, and you can change it on the domain’s page at any time.') }}</p>
                <ul>
                    <li>{{ __('A person is hidden from the start, unless they decide otherwise when they order. An organisation is shown, unless it ticks the box: many want to be found.') }}</li>
                    <li>{{ __('Making a holder public takes the holder’s own consent. Others keep copies of the public record, so hiding the details again doesn’t remove them everywhere.') }}</li>
                    <li>{{ __('Dynadot provides the service, and its address stands in the public record instead of the holder’s. Messages sent there come to us, and we pass them on to the holder, except for spam and advertising.') }}
                        <a href="https://www.dynadot.com/community/contact" rel="noopener">{{ __('Dynadot’s contact details') }}</a></li>
                    <li>{{ __('Hidden or not, the holder answers for the domain. Report abuse, or a name that infringes your rights, with our report form. We handle every report the same way.') }}
                        <a href="{{ route('abuse.create') }}">{{ __('The report form') }}</a></li>
                    <li>{{ __('We never make a holder public because somebody asks. Who may be told the details is said below. Dynadot and the registry always have them, and can disclose them when the law or ICANN’s rules require it.') }}</li>
                    <li>{{ __('It ends when you switch it off, or when the domain leaves us.') }}</li>
                </ul>
                @if ($without !== [])
                    <details class="more-choices">
                        <summary>{{ __('Endings that don’t allow WHOIS privacy') }} ({{ count($without) }})</summary>
                        <p>{{ implode(', ', $without) }}</p>
                        <p>{{ __('Their registries decide what the public record shows, and that can be the holder’s name, address, email address and phone number.') }}</p>
                    </details>
                @endif
                <p><a href="{{ route('support.create') }}">{{ __('Questions about WHOIS privacy? Write to us.') }}</a></p>
            @endif

            <h2 id="requests">{{ __('Asking for registration data') }}</h2>
            <p>{{ __('Authorities, and others with a legitimate interest, can ask for a domain’s registration data with our report form: choose “Request for registration data” and tell us who you are, which domain, what you need and why. We answer within 72 hours, free of charge, and give personal data only where the law allows it.') }} {{ __('This goes for holders hidden by WHOIS privacy too.') }}</p>
            <p><a href="{{ route('abuse.create') }}">{{ __('The report form') }}</a></p>

            <h2 id="rights">{{ __('Your rights as a registrant') }}</h2>
            <p>{{ __('For endings sold through Dynadot, ICANN sets out what registrants can expect:') }}</p>
            <ul>
                <li><a href="https://www.icann.org/resources/pages/benefits-2013-09-16-en" rel="noopener">{{ __('ICANN: Registrants’ Benefits and Responsibilities') }}</a></li>
                <li><a href="https://www.icann.org/resources/pages/educational-2012-02-25-en" rel="noopener">{{ __('ICANN: information for registrants') }}</a></li>
            </ul>
            <p><a href="{{ route('prices') }}">{{ __('Prices, renewals and reminders') }}</a></p>
        </div>
    </section>
@endsection
