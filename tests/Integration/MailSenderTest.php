<?php

namespace Wexample\SymfonyMail\Tests\Integration;

use LogicException;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Twig\Error\RuntimeError;
use Wexample\SymfonyMail\Entity\Mail;
use Wexample\SymfonyMail\Enum\MailStatus;
use Wexample\SymfonyMail\Repository\MailRepository;
use Wexample\SymfonyMail\Service\MailSenderService;
use Wexample\SymfonyMail\Tests\Fixtures\Log\RecordingLogger;
use Wexample\SymfonyMail\Tests\Fixtures\Recipient\Account;
use Wexample\SymfonyMail\Tests\Fixtures\Recipient\Contact;
use Wexample\SymfonyMail\Tests\Fixtures\Transport\DeliveringTransport;
use Wexample\SymfonyMail\Tests\Fixtures\Transport\RefusingTransport;
use Wexample\SymfonyTranslations\Translation\Translator;

class MailSenderTest extends AbstractMailboxTestCase
{
    private const string SECRET_LINK = 'https://app.test/login?token=s3cr3t-t0k3n';

    public function testTheTextsComeFromTheYmlBesideTheTemplate(): void
    {
        $this->getSender()->send($this->buildGreeting());

        $mail = $this->getMailbox()->last('ada@app.test');

        $this->assertSame('Hello', $mail->subject);
        $this->assertStringContainsString('Hello Ada, here is your link.', (string) $mail->html);
        $this->assertSame([self::SECRET_LINK], $mail->links);
    }

    public function testTheHtmlIsDrawnInTheLayout(): void
    {
        $this->getSender()->send($this->buildGreeting());

        $html = (string) $this->getMailbox()->last()->html;

        $this->assertStringContainsString('<html lang="en">', $html);
        $this->assertStringContainsString('Fixture App', $html);
        $this->assertStringContainsString('This mail was sent automatically', $html);
    }

    public function testTheTextPartKeepsTheLinksAddresses(): void
    {
        $this->getSender()->send($this->buildGreeting());

        $this->assertSame(
            "Fixture App\n\nHello Ada, here is your link.\n\nSign in: ".self::SECRET_LINK."\n\n--\nThis mail was sent automatically, please do not reply to it.\n",
            $this->getMailbox()->last()->text
        );
    }

    public function testTheSenderIsTheMailers(): void
    {
        $this->getSender()->send($this->buildGreeting());

        $this->assertSame(['"App" <no-reply@app.test>'], $this->getMailbox()->last()->from);
    }

    public function testTheLocaleGivenWinsOverTheCurrentOne(): void
    {
        $translator = $this->getTranslator();
        $translator->setLocale('en');

        $this->getSender()->send($this->buildGreeting(), 'fr');

        $mail = $this->getMailbox()->last();
        $this->assertSame('Bonjour', $mail->subject);
        $this->assertStringContainsString('Bonjour Ada, voici votre lien.', (string) $mail->html);
        $this->assertStringContainsString('<html lang="fr">', (string) $mail->html);
        $this->assertStringContainsString('merci de ne pas y répondre', (string) $mail->html);

        // The request goes on in its own language.
        $this->assertSame('en', $translator->getLocale());
    }

    public function testWithoutALocaleTheDefaultOneIsUsedNotTheCurrentOne(): void
    {
        $this->getTranslator()->setLocale('fr');

        $this->getSender()->send($this->buildGreeting());

        $this->assertSame('Hello', $this->getMailbox()->last()->subject);
    }

    public function testARecipientReceivesItsMailsInItsOwnLanguage(): void
    {
        $this->getTranslator()->setLocale('en');

        $this->getSender()->sendTo((new Account('zoe@app.test'))->setLocale('fr'), $this->buildGreeting(false));

        $mail = $this->getMailbox()->last();
        $this->assertSame(['zoe@app.test'], $mail->recipients);
        $this->assertSame('Bonjour', $mail->subject);
    }

    public function testARecipientWithoutALanguageReceivesTheDefaultOne(): void
    {
        $this->getTranslator()->setLocale('fr');

        $this->getSender()->sendTo(new Account('zoe@app.test'), $this->buildGreeting(false));
        $this->getSender()->sendTo(new Contact('bob@app.test'), $this->buildGreeting(false));

        $this->assertSame('Hello', $this->getMailbox()->last('zoe@app.test')->subject);
        $this->assertSame('Hello', $this->getMailbox()->last('bob@app.test')->subject);
    }

    public function testARecipientWithoutAnAddressIsRefused(): void
    {
        $this->expectException(LogicException::class);

        $this->getSender()->sendTo(new Contact(null), $this->buildGreeting(false));
    }

    public function testATextOnlyMailIsSentWithoutTheLayout(): void
    {
        $this->getSender()->send(
            (new TemplatedEmail())
                ->to('ada@app.test')
                ->textTemplate('@front/mails/notice.txt.twig'),
            'fr'
        );

        $mail = $this->getMailbox()->last();
        $this->assertSame('Avis', $mail->subject);
        $this->assertNull($mail->html);
        $this->assertSame("Un avis en texte seul.\n", $mail->text);
    }

    public function testTheJournalKeepsAMailWithoutItsBody(): void
    {
        $this->getSender()->send($this->buildGreeting());

        $mail = $this->getJournal()[0];

        $this->assertSame(MailStatus::SENT, $mail->getStatus());
        $this->assertSame(['ada@app.test'], $mail->getTo());
        $this->assertSame(['"App" <no-reply@app.test>'], $mail->getFrom());
        $this->assertSame('Hello', $mail->getSubject());
        $this->assertSame('@front/mails/greeting.html.twig', $mail->getTemplate());
        $this->assertFalse($mail->isBodyKept());
    }

    public function testTheJournalKeepsTheBodyWhenAsked(): void
    {
        $this->getSender()->send($this->buildGreeting(), keepBody: true);

        $mail = $this->getJournal()[0];

        $this->assertStringContainsString('Hello Ada, here is your link.', (string) $mail->getText());
        $this->assertStringContainsString('Hello Ada, here is your link.', (string) $this->getMailbox()->last()->text);
    }

    public function testAKeptBodyIsDrawnInTheLocaleGivenToo(): void
    {
        $translator = $this->getTranslator();
        $translator->setLocale('en');

        $this->getSender()->send($this->buildGreeting(), 'fr', keepBody: true);

        $mail = $this->getJournal()[0];
        $this->assertSame('Bonjour', $mail->getSubject());
        $this->assertStringContainsString('Bonjour Ada, voici votre lien.', (string) $mail->getText());
        $this->assertStringContainsString('Bonjour Ada, voici votre lien.', (string) $this->getMailbox()->last()->html);

        // The request goes on in its own language.
        $this->assertSame('en', $translator->getLocale());
    }

    public function testAMailForNobodyIsJournaledAsDropped(): void
    {
        // The mailbox keeps every mail; a transport that delivers drops this one.
        $sender = new MailSenderService(
            new DeliveringTransport(static::getContainer()->get('event_dispatcher')),
            $this->getTranslator(),
            '@WexampleSymfonyMailBundle/mails/layout.html.twig',
            '@WexampleSymfonyMailBundle/mails/layout.txt.twig',
            null,
            'en',
            static::getContainer()->get(MailRepository::class),
            static::getContainer()->get('twig'),
        );

        $this->assertNull($sender->send($this->buildGreeting()));
        $this->assertSame(MailStatus::DROPPED, $this->getJournal()[0]->getStatus());
    }

    public function testAMailThatFailsToRenderIsJournaledAsFailed(): void
    {
        // Twig fails inside the transport, which renders the mail as it sends
        // it: not a transport exception, and still a mail that never left.
        $sender = new MailSenderService(
            new class (static::getContainer()->get('event_dispatcher')) extends AbstractTransport {
                protected function doSend(SentMessage $message): void
                {
                    throw new RuntimeError('Variable "name" does not exist.');
                }

                public function __toString(): string
                {
                    return 'failing://';
                }
            },
            $this->getTranslator(),
            '@WexampleSymfonyMailBundle/mails/layout.html.twig',
            '@WexampleSymfonyMailBundle/mails/layout.txt.twig',
            null,
            'en',
            static::getContainer()->get(MailRepository::class),
            static::getContainer()->get('twig'),
        );

        try {
            // To a domain that receives mail, as one reserved for tests never
            // reaches the transport.
            $sender->send($this->buildGreeting()->to('ada@wexample.com'));
            $this->fail('The failure did not reach the caller.');
        } catch (RuntimeError) {
        }

        $this->assertSame(MailStatus::FAILED, $this->getJournal()[0]->getStatus());
    }

    /**
     * @return list<Mail>
     */
    private function getJournal(): array
    {
        $this->getEntityManager()->clear();

        return static::getContainer()->get(MailRepository::class)->findLatest(10);
    }

    public function testASecretNeverReachesTheLogs(): void
    {
        $logger = static::getContainer()->get('logger');
        $this->getSender()->send($this->buildGreeting());

        $refusing = new MailSenderService(
            new RefusingTransport(static::getContainer()->get('event_dispatcher'), $logger),
            $this->getTranslator(),
            '@WexampleSymfonyMailBundle/mails/layout.html.twig',
            '@WexampleSymfonyMailBundle/mails/layout.txt.twig',
            null,
            'en',
            static::getContainer()->get(MailRepository::class),
            static::getContainer()->get('twig'),
        );

        try {
            // To a domain that receives mail: one reserved for tests is not
            // handed to a real transport at all.
            $refusing->send($this->buildGreeting()->to('ada@wexample.com'));
            $this->fail('The refusing transport sent the mail.');
        } catch (TransportException) {
        }

        $this->assertInstanceOf(RecordingLogger::class, $logger);
        foreach ($logger->records as $record) {
            $this->assertStringNotContainsString('s3cr3t-t0k3n', $record);
        }
    }

    private function buildGreeting(bool $addressed = true): TemplatedEmail
    {
        $email = $addressed ? (new TemplatedEmail())->to('ada@app.test') : new TemplatedEmail();

        return $email
            ->htmlTemplate('@front/mails/greeting.html.twig')
            ->context([
                'name' => 'Ada',
                'link' => self::SECRET_LINK,
            ]);
    }

    private function getSender(): MailSenderService
    {
        return static::getContainer()->get('test.sender');
    }

    private function getTranslator(): Translator
    {
        return static::getContainer()->get('test.translator');
    }
}
